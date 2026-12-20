<?php

namespace App\Modules\AccountsReceivable\Actions;

use App\Modules\AccountsReceivable\Enums\ChequeStatus;
use App\Modules\AccountsReceivable\Enums\EntryType;
use App\Modules\AccountsReceivable\Enums\PaymentMethod;
use App\Modules\AccountsReceivable\Enums\PaymentStatus;
use App\Modules\AccountsReceivable\Models\CollectionDiscrepancy;
use App\Modules\AccountsReceivable\Models\CustomerAllocation;
use App\Modules\AccountsReceivable\Models\CustomerCheque;
use App\Modules\AccountsReceivable\Models\CustomerPayment;
use App\Modules\AccountsReceivable\Models\InvoiceReceivable;
use App\Modules\AccountsReceivable\Models\ReceivableEntry;
use App\Modules\AccountsReceivable\Services\ArScope;
use App\Modules\AccountsReceivable\Services\InvoiceSettlement;
use App\Modules\AccountsReceivable\Services\ReceivableLedger;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer payments, cheques and allocations (ADR-061..063).
 *
 * draft -> submitted -> verified (credit posted through ReceivableLedger) | rejected.
 * Cash and bank transfers become receivable credit when a cashier verifies
 * them; a cheque is accepted into pending_clearance and only credits the
 * customer when it CLEARS. Whatever is not allocated stays an advance.
 *
 * Allocations: planned while the payment is unverified (they reserve the
 * invoice), applied once verified (the invoice settles), released when undone.
 * Never deleted.
 *
 * Lock order (all paths): payment -> cheque -> receivable account (ledger)
 * -> invoice receivables (ascending id). Two users therefore serialise on the
 * payment, and invoices are always locked in the same order.
 */
final class ManageCustomerPayments
{
    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly ReceivableLedger $ledger,
        private readonly InvoiceSettlement $settlement,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, array $data): CustomerPayment
    {
        $organizationId = $actor->organizationId();
        $this->numbers->ensureSeries($organizationId, DocumentType::CustomerPayment);

        return DB::transaction(function () use ($actor, $data, $organizationId): CustomerPayment {
            $customer = $this->customer($actor, (string) $data['customer_id']);
            $method = PaymentMethod::from((string) $data['method']);

            $payment = new CustomerPayment;
            $payment->organization_id = $organizationId;
            $payment->branch_id = $actor->branchId();
            $payment->number = $this->numbers->next($organizationId, DocumentType::CustomerPayment);
            $payment->customer_id = $customer->id;
            $payment->currency_code = $customer->currency_code;
            $payment->method = $method;
            $payment->status = PaymentStatus::Draft;
            $payment->allocated_amount = '0.0000';
            $payment->created_by = (int) $actor->getAuthIdentifier();
            $this->fill($payment, $data, $actor);
            $this->saveOrDuplicate(fn () => $payment->save());

            if ($method === PaymentMethod::Cheque) {
                $this->saveCheque($actor, $payment, (array) ($data['cheque'] ?? []));
            }
            $this->event($payment, 'created', null, $payment->status->value, null, $payment->created_by);
            $this->audit->record('customer_payment.created', 'accounts_receivable', $payment, [], $this->snapshot($payment));

            if (! empty($data['allocations'])) {
                $this->allocateLocked($actor, $payment, (array) $data['allocations']);
            }

            return $payment->refresh();
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, CustomerPayment $payment, array $data): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $data): CustomerPayment {
            $payment = $this->lock($payment);
            if ($payment->status !== PaymentStatus::Draft) {
                throw new BusinessRuleViolation('Only draft payments can be edited.', 'PAYMENT_LOCKED', status: 409);
            }
            $before = $this->snapshot($payment);
            if (BigDecimal::of((string) ($data['amount'] ?? $payment->amount))->isLessThan($payment->allocated_amount)) {
                throw new BusinessRuleViolation('The amount cannot be below what is already allocated.', 'AMOUNT_BELOW_ALLOCATED', ['amount' => ['Release allocations first.']], 409);
            }
            $this->fill($payment, $data, $actor);
            $this->saveOrDuplicate(fn () => $payment->save());
            if ($payment->method === PaymentMethod::Cheque && isset($data['cheque'])) {
                $this->saveCheque($actor, $payment, (array) $data['cheque']);
            }
            $this->audit->record('customer_payment.updated', 'accounts_receivable', $payment, $before, $this->snapshot($payment), [], (int) $actor->getAuthIdentifier());

            return $payment;
        });
    }

    public function submit(OrganizationMember $actor, CustomerPayment $payment): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment): CustomerPayment {
            $payment = $this->lock($payment);
            $payment->status->assertCanTransitionTo(PaymentStatus::Submitted);
            if ($payment->method === PaymentMethod::BankTransfer && ($payment->reference === null || $payment->bank_name === null || $payment->transfer_date === null)) {
                throw new BusinessRuleViolation('A bank transfer needs the bank, the transfer reference and the transfer date.', 'TRANSFER_DETAILS_REQUIRED', [
                    'reference' => ['Enter the bank, transfer reference and transfer date.'],
                ]);
            }
            if ($payment->method === PaymentMethod::Cheque && ! CustomerCheque::query()->where('customer_payment_id', $payment->id)->exists()) {
                throw new BusinessRuleViolation('Record the cheque details first.', 'CHEQUE_DETAILS_REQUIRED', ['cheque' => ['Cheque details are required.']]);
            }
            $this->move($payment, PaymentStatus::Submitted, 'submitted', null, $actor);
            $payment->submitted_by = (int) $actor->getAuthIdentifier();
            $payment->submitted_at = now();
            $payment->save();
            $this->audit->recordUpdate('customer_payment.submitted', 'accounts_receivable', $payment);

            return $payment;
        });
    }

    /**
     * Cashier verification. Cash/other/bank transfer: posts the receivable credit.
     * Cheque: accepts it into pending_clearance (no ledger entry until it clears).
     * receivedAmount is what was really received; a difference raises a discrepancy.
     */
    public function verify(OrganizationMember $actor, CustomerPayment $payment, ?string $receivedAmount = null, ?string $note = null): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $receivedAmount, $note): CustomerPayment {
            $payment = $this->lock($payment);
            if ($payment->status !== PaymentStatus::Submitted) {
                throw new BusinessRuleViolation('Only submitted payments can be verified.', 'PAYMENT_NOT_SUBMITTED', status: 409);
            }
            if ($payment->collected_by_representative_id !== null && (int) $payment->submitted_by === (int) $actor->getAuthIdentifier()) {
                throw new BusinessRuleViolation('A representative collection must be verified by someone other than the person who submitted it.', 'SELF_VERIFICATION', [], 403);
            }

            if ($receivedAmount !== null && ! BigDecimal::of($receivedAmount)->isEqualTo($payment->amount)) {
                if ($payment->method === PaymentMethod::Cheque) {
                    throw new BusinessRuleViolation('The amount of a cheque cannot differ from the cheque; reject and re-record it.', 'CHEQUE_AMOUNT_MISMATCH', status: 409);
                }
                $this->recordDiscrepancy($actor, $payment, (string) BigDecimal::of($receivedAmount)->toScale(4));
            }

            if ($payment->method === PaymentMethod::Cheque) {
                $this->move($payment, PaymentStatus::PendingClearance, 'cheque_accepted', $note, $actor);
                $payment->save();
                $this->audit->recordUpdate('customer_payment.cheque_accepted', 'accounts_receivable', $payment);

                return $payment;
            }

            $this->settleVerified($actor, $payment, 'verified', $note);

            return $payment;
        }, attempts: 3);
    }

    public function reject(OrganizationMember $actor, CustomerPayment $payment, string $reason): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): CustomerPayment {
            $payment = $this->lock($payment);
            $payment->status->assertCanTransitionTo(PaymentStatus::Rejected);
            $cheque = $this->lockCheque($payment);
            $this->releaseActive($actor, $payment, 'Payment rejected: '.$reason);
            if ($cheque !== null && $cheque->status->canTransitionTo(ChequeStatus::Cancelled)) {
                $cheque->status = ChequeStatus::Cancelled;
                $cheque->status_reason = $reason;
                $cheque->save();
            }
            $this->move($payment, PaymentStatus::Rejected, 'rejected', $reason, $actor);
            $payment->rejected_by = (int) $actor->getAuthIdentifier();
            $payment->rejected_at = now();
            $payment->status_reason = $reason;
            $payment->save();
            $this->audit->recordUpdate('customer_payment.rejected', 'accounts_receivable', $payment, ['reason' => $reason]);

            return $payment;
        });
    }

    /** Reverses a verified payment: allocations are released and the ledger credit is reversed. */
    public function reverse(OrganizationMember $actor, CustomerPayment $payment, string $reason): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): CustomerPayment {
            $payment = $this->lock($payment);
            $payment->status->assertCanTransitionTo(PaymentStatus::Reversed);
            $cheque = $this->lockCheque($payment);
            $this->reverseLocked($actor, $payment, $reason, 'payment_reversal');
            if ($cheque !== null && $cheque->status->canTransitionTo(ChequeStatus::Reversed)) {
                $cheque->status = ChequeStatus::Reversed;
                $cheque->status_reason = $reason;
                $cheque->save();
            }

            return $payment;
        });
    }

    // ---- cheques ---------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCheque(OrganizationMember $actor, CustomerCheque $cheque, array $data): CustomerCheque
    {
        return DB::transaction(function () use ($actor, $cheque, $data): CustomerCheque {
            $payment = $this->lock(CustomerPayment::query()->findOrFail($cheque->customer_payment_id));
            $cheque = CustomerCheque::query()->lockForUpdate()->findOrFail($cheque->id);
            if ($cheque->status !== ChequeStatus::Received || ! in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Submitted, PaymentStatus::PendingClearance], true)) {
                throw new BusinessRuleViolation('Cheque details can only be corrected before the cheque is deposited.', 'CHEQUE_LOCKED', status: 409);
            }
            $keys = ['cheque_number', 'bank_name', 'bank_branch', 'cheque_date'];
            $before = $cheque->only($keys);
            $this->fillCheque($cheque, $data);
            $cheque->updated_by = (int) $actor->getAuthIdentifier();
            $this->saveOrDuplicate(fn () => $cheque->save());
            $this->audit->record('customer_cheque.updated', 'accounts_receivable', $payment, $before, $cheque->only($keys), ['cheque' => $cheque->ulid], (int) $actor->getAuthIdentifier());

            return $cheque;
        });
    }

    public function depositCheque(OrganizationMember $actor, CustomerCheque $cheque, string $depositAccount, ?string $depositReference, string $depositedOn): CustomerCheque
    {
        return DB::transaction(function () use ($actor, $cheque, $depositAccount, $depositReference, $depositedOn): CustomerCheque {
            $payment = $this->lock(CustomerPayment::query()->findOrFail($cheque->customer_payment_id));
            $cheque = CustomerCheque::query()->lockForUpdate()->findOrFail($cheque->id);
            if ($payment->status !== PaymentStatus::PendingClearance) {
                throw new BusinessRuleViolation('The cheque must be accepted by the cashier before it is deposited.', 'CHEQUE_NOT_ACCEPTED', status: 409);
            }
            $cheque->status->assertCanTransitionTo(ChequeStatus::Deposited);
            BusinessDates::assertNotFuture($cheque->organization_id, $depositedOn, 'deposited_on');
            $cheque->status = ChequeStatus::Deposited;
            $cheque->deposit_account = $depositAccount;
            $cheque->deposit_reference = $depositReference;
            $cheque->deposited_on = Carbon::parse($depositedOn);
            $cheque->updated_by = (int) $actor->getAuthIdentifier();
            $cheque->save();
            $this->event($payment, 'cheque_deposited', null, null, $depositReference, (int) $actor->getAuthIdentifier());
            $this->audit->record('customer_cheque.deposited', 'accounts_receivable', $payment, [], ['cheque' => $cheque->ulid, 'deposited_on' => $depositedOn], [], (int) $actor->getAuthIdentifier());

            return $cheque;
        });
    }

    /** Clearance is the moment the receivable is reduced (ADR-061). */
    public function clearCheque(OrganizationMember $actor, CustomerCheque $cheque, string $clearedOn): CustomerCheque
    {
        return DB::transaction(function () use ($actor, $cheque, $clearedOn): CustomerCheque {
            $payment = $this->lock(CustomerPayment::query()->findOrFail($cheque->customer_payment_id));
            $cheque = CustomerCheque::query()->lockForUpdate()->findOrFail($cheque->id);
            $cheque->status->assertCanTransitionTo(ChequeStatus::Cleared);
            if ($payment->status !== PaymentStatus::PendingClearance) {
                throw new BusinessRuleViolation('This cheque payment is not awaiting clearance.', 'PAYMENT_NOT_PENDING_CLEARANCE', status: 409);
            }
            BusinessDates::assertNotFuture($cheque->organization_id, $clearedOn, 'cleared_on');
            $cheque->status = ChequeStatus::Cleared;
            $cheque->cleared_on = Carbon::parse($clearedOn);
            $cheque->updated_by = (int) $actor->getAuthIdentifier();
            $cheque->save();
            $this->settleVerified($actor, $payment, 'cheque_cleared', null);

            return $cheque;
        }, attempts: 3);
    }

    public function dishonourCheque(OrganizationMember $actor, CustomerCheque $cheque, string $reason, string $dishonouredOn): CustomerCheque
    {
        return DB::transaction(function () use ($actor, $cheque, $reason, $dishonouredOn): CustomerCheque {
            $payment = $this->lock(CustomerPayment::query()->findOrFail($cheque->customer_payment_id));
            $cheque = CustomerCheque::query()->lockForUpdate()->findOrFail($cheque->id);
            $cheque->status->assertCanTransitionTo(ChequeStatus::Dishonoured);
            BusinessDates::assertNotFuture($cheque->organization_id, $dishonouredOn, 'dishonoured_on');
            $wasCleared = $cheque->status === ChequeStatus::Cleared;
            $cheque->status = ChequeStatus::Dishonoured;
            $cheque->status_reason = $reason;
            $cheque->dishonoured_on = Carbon::parse($dishonouredOn);
            $cheque->updated_by = (int) $actor->getAuthIdentifier();
            $cheque->save();
            if ($wasCleared) {
                // The receivable is restored through a ledger reversal; the payment and cheque stay on record.
                $this->reverseLocked($actor, $payment, 'Cheque dishonoured: '.$reason, 'cheque_dishonour');
            } else {
                $this->releaseActive($actor, $payment, 'Cheque dishonoured: '.$reason);
                $this->move($payment, PaymentStatus::Rejected, 'cheque_dishonoured', $reason, $actor);
                $payment->status_reason = $reason;
                $payment->rejected_by = (int) $actor->getAuthIdentifier();
                $payment->rejected_at = now();
                $payment->save();
            }
            $this->audit->record('customer_cheque.dishonoured', 'accounts_receivable', $payment, [], ['cheque' => $cheque->ulid, 'reason' => $reason, 'was_cleared' => $wasCleared], [], (int) $actor->getAuthIdentifier());

            return $cheque;
        }, attempts: 3);
    }

    // ---- allocations -----------------------------------------------------------------------------

    /**
     * Allocates (part of) the payment to invoices. Pass explicit lines, or a strategy
     * (oldest_due_first | oldest_invoice_first) to have them proposed - never implicit.
     *
     * @param  list<array{invoice_id: string, amount: string}>  $allocations
     */
    public function allocate(OrganizationMember $actor, CustomerPayment $payment, array $allocations, ?string $strategy = null): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $allocations, $strategy): CustomerPayment {
            $payment = $this->lock($payment);
            if ($strategy !== null) {
                $allocations = $this->plan($payment, $strategy);
            }

            return $this->allocateLocked($actor, $payment, $allocations);
        }, attempts: 3);
    }

    public function releaseAllocation(OrganizationMember $actor, CustomerPayment $payment, CustomerAllocation $allocation, string $reason): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $allocation, $reason): CustomerPayment {
            $payment = $this->lock($payment);
            $allocation = CustomerAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            if ($allocation->customer_payment_id !== $payment->id || $allocation->status === CustomerAllocation::RELEASED) {
                throw new BusinessRuleViolation('This allocation is not active.', 'ALLOCATION_NOT_ACTIVE', status: 409);
            }
            $invoices = $this->settlement->lock([$allocation->invoice_receivable_id]);
            $this->release($actor, $payment, $allocation, $invoices->get($allocation->invoice_receivable_id), $reason);
            $this->audit->record('customer_payment.allocation_released', 'accounts_receivable', $payment, [], ['amount' => $allocation->amount, 'reason' => $reason], [], (int) $actor->getAuthIdentifier());

            return $payment;
        });
    }

    /**
     * Open invoices of the customer, in the order a strategy would fill them.
     *
     * @return list<array{invoice: InvoiceReceivable, amount: string}>
     */
    public function eligible(CustomerPayment $payment, string $strategy = 'oldest_due_first'): array
    {
        $order = match ($strategy) {
            'oldest_due_first' => ['due_date', 'id'],
            'oldest_invoice_first' => ['invoice_date', 'id'],
            default => throw new BusinessRuleViolation('Unknown allocation strategy.', 'STRATEGY_UNKNOWN', ['strategy' => ['Use oldest_due_first or oldest_invoice_first.']]),
        };
        $query = InvoiceReceivable::query()->where('customer_id', $payment->customer_id)->where('currency_code', $payment->currency_code)
            ->where('is_disputed', false)->whereRaw('total - settled_amount - reserved_amount > 0');
        foreach ($order as $column) {
            $query->orderBy($column);
        }
        $remaining = BigDecimal::of($payment->unallocated());
        $plan = [];
        foreach ($query->get() as $invoice) {
            if (! $remaining->isPositive()) {
                break;
            }
            $take = BigDecimal::min($remaining, $invoice->allocatable());
            $plan[] = ['invoice' => $invoice, 'amount' => (string) $take->toScale(4)];
            $remaining = $remaining->minus($take);
        }

        return $plan;
    }

    // ---- internals -------------------------------------------------------------------------------

    /** @return list<array{invoice_id: string, amount: string}> */
    private function plan(CustomerPayment $payment, string $strategy): array
    {
        $lines = [];
        foreach ($this->eligible($payment, $strategy) as $row) {
            $ulid = (string) SalesInvoice::query()->whereKey($row['invoice']->sales_invoice_id)->value('ulid');
            $lines[] = ['invoice_id' => $ulid, 'amount' => $row['amount']];
        }
        if ($lines === []) {
            throw new BusinessRuleViolation('There is nothing to allocate to.', 'NOTHING_TO_ALLOCATE', status: 409);
        }

        return $lines;
    }

    /**
     * @param  list<array{invoice_id: string, amount: string}>  $allocations
     */
    private function allocateLocked(OrganizationMember $actor, CustomerPayment $payment, array $allocations): CustomerPayment
    {
        if (! in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Submitted, PaymentStatus::PendingClearance, PaymentStatus::Verified], true)) {
            throw new BusinessRuleViolation('This payment can no longer be allocated.', 'PAYMENT_NOT_ALLOCATABLE', status: 409);
        }
        if ($allocations === []) {
            throw new BusinessRuleViolation('Choose at least one invoice.', 'ALLOCATIONS_REQUIRED', ['allocations' => ['Choose at least one invoice.']]);
        }
        $applied = $payment->status === PaymentStatus::Verified;
        $salesIds = SalesInvoice::query()->where('organization_id', $payment->organization_id)->whereIn('ulid', array_column($allocations, 'invoice_id'))->pluck('id', 'ulid');
        $rows = InvoiceReceivable::query()->whereIn('sales_invoice_id', $salesIds->values())->get()->keyBy('sales_invoice_id');
        $locked = $this->settlement->lock($rows->pluck('id')->all());

        $seen = [];
        foreach ($allocations as $index => $line) {
            $field = "allocations.{$index}";
            $salesId = $salesIds->get($line['invoice_id']);
            $row = $salesId === null ? null : $rows->get($salesId);
            $row = $row === null ? null : $locked->get($row->id);
            if ($row === null || $row->customer_id !== $payment->customer_id) {
                throw new BusinessRuleViolation('The invoice is not an open receivable of this customer.', 'INVOICE_NOT_ALLOCATABLE', ["{$field}.invoice_id" => ['Not an open invoice of this customer.']]);
            }
            if ($row->currency_code !== $payment->currency_code) {
                throw new BusinessRuleViolation('The invoice is in another currency.', 'CURRENCY_MISMATCH', ["{$field}.invoice_id" => ['Currency differs from the payment.']]);
            }
            if (isset($seen[$row->id]) || CustomerAllocation::query()->where('customer_payment_id', $payment->id)->where('invoice_receivable_id', $row->id)->where('status', '!=', CustomerAllocation::RELEASED)->exists()) {
                throw new BusinessRuleViolation('This invoice is already allocated from this payment; release that allocation first.', 'ALLOCATION_DUPLICATE', ["{$field}.invoice_id" => ['Already allocated.']], 409);
            }
            $seen[$row->id] = true;
            if (! preg_match('/^\d{1,15}(\.\d{1,4})?$/', (string) $line['amount']) || ! BigDecimal::of($line['amount'])->isPositive()) {
                throw new BusinessRuleViolation('The amount must be greater than zero.', 'AMOUNT_INVALID', ["{$field}.amount" => ['Enter an amount above zero.']]);
            }
            $amount = (string) BigDecimal::of($line['amount'])->toScale(4);
            if (BigDecimal::of($amount)->isGreaterThan($payment->unallocated())) {
                throw new BusinessRuleViolation("Only {$payment->unallocated()} of this payment is left to allocate.", 'ALLOCATION_EXCEEDS_PAYMENT', ["{$field}.amount" => ['More than the unallocated payment.']], 409);
            }

            if ($applied) {
                $this->settlement->settleDirect($row, $amount);
            } else {
                $this->settlement->reserve($row, $amount);
            }
            $allocation = new CustomerAllocation([
                'organization_id' => $payment->organization_id,
                'customer_id' => $payment->customer_id,
                'customer_payment_id' => $payment->id,
                'invoice_receivable_id' => $row->id,
                'amount' => $amount,
                'status' => $applied ? CustomerAllocation::APPLIED : CustomerAllocation::PLANNED,
                'allocated_by' => (int) $actor->getAuthIdentifier(),
                'applied_at' => $applied ? now() : null,
            ]);
            $allocation->save();
            $payment->allocated_amount = (string) BigDecimal::of($payment->allocated_amount)->plus($amount)->toScale(4);
            $payment->save();
            $this->audit->record('customer_payment.allocated', 'accounts_receivable', $payment, [], ['invoice' => $row->number, 'amount' => $amount, 'status' => $allocation->status], [], (int) $actor->getAuthIdentifier());
        }

        return $payment;
    }

    /** Posts the receivable credit, turns planned allocations into applied, marks the payment verified. */
    private function settleVerified(OrganizationMember $actor, CustomerPayment $payment, string $event, ?string $note): void
    {
        $customer = Customer::query()->findOrFail($payment->customer_id);
        $entry = $this->ledger->post(
            $customer, EntryType::Payment, $payment->amount, $payment->currency_code, 'customer_payment', $payment->id,
            Carbon::parse($payment->collection_date->toDateString()), $actor,
            [
                'number' => $payment->number, 'description' => 'Payment '.$payment->number.' ('.$payment->method->label().')',
                'sales_representative_id' => $payment->collected_by_representative_id ?? $customer->sales_representative_id,
                'branch_id' => $payment->branch_id, 'posting_date' => BusinessDates::today($payment->organization_id),
            ],
        );

        $planned = CustomerAllocation::query()->where('customer_payment_id', $payment->id)->where('status', CustomerAllocation::PLANNED)->orderBy('invoice_receivable_id')->lockForUpdate()->get();
        $invoices = $this->settlement->lock($planned->pluck('invoice_receivable_id')->unique()->all());
        foreach ($planned as $allocation) {
            $this->settlement->settleReserved($invoices->get($allocation->invoice_receivable_id), $allocation->amount);
            $allocation->status = CustomerAllocation::APPLIED;
            $allocation->applied_at = now();
            $allocation->save();
        }

        $this->move($payment, PaymentStatus::Verified, $event, $note, $actor);
        $payment->ledger_entry_id = $entry->id;
        $payment->verified_by = (int) $actor->getAuthIdentifier();
        $payment->verified_at = now();
        $payment->save();
        $this->audit->recordUpdate('customer_payment.'.$event, 'accounts_receivable', $payment, ['entry' => $entry->ulid]);
    }

    private function reverseLocked(OrganizationMember $actor, CustomerPayment $payment, string $reason, string $sourceType): void
    {
        if ($payment->ledger_entry_id === null) {
            throw new BusinessRuleViolation('This payment has not been posted.', 'PAYMENT_NOT_POSTED', status: 409);
        }
        $entry = ReceivableEntry::query()->findOrFail($payment->ledger_entry_id);
        $customer = Customer::query()->findOrFail($payment->customer_id);
        $this->ledger->accountFor($customer);
        $this->releaseActive($actor, $payment, $reason);
        $reversal = $this->ledger->reverse($entry, $sourceType, $payment->id, Carbon::now(), $actor, $reason);
        $this->move($payment, PaymentStatus::Reversed, $sourceType, $reason, $actor);
        $payment->reversal_entry_id = $reversal->id;
        $payment->reversed_by = (int) $actor->getAuthIdentifier();
        $payment->reversed_at = now();
        $payment->status_reason = $reason;
        $payment->save();
        $this->audit->recordUpdate('customer_payment.'.$sourceType, 'accounts_receivable', $payment, ['reason' => $reason]);
    }

    /** Releases every active allocation (planned or applied) of the payment. */
    private function releaseActive(OrganizationMember $actor, CustomerPayment $payment, string $reason): void
    {
        $active = CustomerAllocation::query()->where('customer_payment_id', $payment->id)->where('status', '!=', CustomerAllocation::RELEASED)->orderBy('invoice_receivable_id')->lockForUpdate()->get();
        if ($active->isEmpty()) {
            return;
        }
        $invoices = $this->settlement->lock($active->pluck('invoice_receivable_id')->unique()->all());
        foreach ($active as $allocation) {
            $this->release($actor, $payment, $allocation, $invoices->get($allocation->invoice_receivable_id), $reason);
        }
    }

    private function release(OrganizationMember $actor, CustomerPayment $payment, CustomerAllocation $allocation, InvoiceReceivable $invoice, string $reason): void
    {
        if ($allocation->status === CustomerAllocation::APPLIED) {
            $this->settlement->releaseSettled($invoice, $allocation->amount);
        } else {
            $this->settlement->releaseReserved($invoice, $allocation->amount);
        }
        $allocation->status = CustomerAllocation::RELEASED;
        $allocation->released_at = now();
        $allocation->released_by = (int) $actor->getAuthIdentifier();
        $allocation->release_reason = $reason;
        $allocation->save();
        $payment->allocated_amount = (string) BigDecimal::of($payment->allocated_amount)->minus($allocation->amount)->toScale(4);
        $payment->save();
    }

    private function recordDiscrepancy(OrganizationMember $actor, CustomerPayment $payment, string $received): void
    {
        if (! BigDecimal::of($received)->isPositive()) {
            throw new BusinessRuleViolation('The received amount must be greater than zero; reject the payment instead.', 'AMOUNT_INVALID', ['received_amount' => ['Enter the amount received.']]);
        }
        if (BigDecimal::of($payment->allocated_amount)->isGreaterThan($received)) {
            throw new BusinessRuleViolation('The received amount is below what is already allocated; release allocations first.', 'AMOUNT_BELOW_ALLOCATED', ['received_amount' => ['Below the allocated amount.']], 409);
        }
        $discrepancy = new CollectionDiscrepancy([
            'organization_id' => $payment->organization_id,
            'customer_payment_id' => $payment->id,
            'sales_representative_id' => $payment->collected_by_representative_id,
            'reported_amount' => $payment->reported_amount,
            'received_amount' => $received,
            'difference' => (string) BigDecimal::of($received)->minus($payment->reported_amount)->toScale(4),
            'status' => CollectionDiscrepancy::OPEN,
            'raised_by' => (int) $actor->getAuthIdentifier(),
        ]);
        $discrepancy->save();
        $payment->amount = $received;
        $payment->save();
        $this->audit->record('customer_collection.discrepancy_raised', 'accounts_receivable', $payment, [], ['reported' => $discrepancy->reported_amount, 'received' => $received], [], (int) $actor->getAuthIdentifier());
    }

    private function move(CustomerPayment $payment, PaymentStatus $to, string $event, ?string $reason, OrganizationMember $actor): void
    {
        $from = $payment->status;
        $from->assertCanTransitionTo($to);
        $payment->status = $to;
        $this->event($payment, $event, $from->value, $to->value, $reason, (int) $actor->getAuthIdentifier());
    }

    private function event(CustomerPayment $payment, string $event, ?string $from, ?string $to, ?string $reason, ?int $userId): void
    {
        DB::table('customer_payment_events')->insert([
            'customer_payment_id' => $payment->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
            'reason' => $reason, 'user_id' => $userId, 'created_at' => now(),
        ]);
    }

    private function lock(CustomerPayment $payment): CustomerPayment
    {
        return CustomerPayment::query()->lockForUpdate()->findOrFail($payment->id);
    }

    private function lockCheque(CustomerPayment $payment): ?CustomerCheque
    {
        return CustomerCheque::query()->where('customer_payment_id', $payment->id)->lockForUpdate()->first();
    }

    private function customer(OrganizationMember $actor, string $ulid): Customer
    {
        $customer = Customer::query()->where('organization_id', $actor->organizationId())->where('ulid', $ulid)->first();
        if ($customer === null || ! ArScope::coversCustomer($actor, $customer)) {
            throw ValidationException::withMessages(['customer_id' => 'The selected customer was not found.']);
        }
        if (! in_array($customer->status, [ApprovalStatus::Active, ApprovalStatus::Inactive], true)) {
            throw new BusinessRuleViolation('Payments can only be recorded for approved customers.', 'CUSTOMER_NOT_APPROVED', ['customer_id' => ['The customer is not approved.']]);
        }

        return $customer;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(CustomerPayment $payment, array $data, OrganizationMember $actor): void
    {
        $amount = (string) BigDecimal::of((string) ($data['amount'] ?? $payment->amount ?? '0'))->toScale(4);
        if (! BigDecimal::of($amount)->isPositive()) {
            throw new BusinessRuleViolation('The amount must be greater than zero.', 'AMOUNT_INVALID', ['amount' => ['Enter an amount above zero.']]);
        }
        $date = (string) ($data['collection_date'] ?? ($payment->exists ? $payment->collection_date->toDateString() : BusinessDates::today($payment->organization_id)));
        BusinessDates::assertNotFuture($payment->organization_id, $date, 'collection_date');
        $payment->amount = $amount;
        $payment->reported_amount = $amount; // only drafts reach here; verification later changes amount, never this
        $payment->collection_date = Carbon::parse($date);
        foreach (['reference', 'bank_name', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $payment->{$key} = $data[$key] === '' ? null : $data[$key];
            }
        }
        if (array_key_exists('account_last4', $data)) {
            $payment->account_last4 = $data['account_last4'] === null ? null : substr(preg_replace('/\D/', '', (string) $data['account_last4']) ?? '', -4);
        }
        if (array_key_exists('transfer_date', $data)) {
            $payment->transfer_date = $data['transfer_date'];
        }
        if (array_key_exists('slip_file_id', $data)) {
            $payment->slip_file_id = $data['slip_file_id'] === null ? null : $this->file($payment->organization_id, (string) $data['slip_file_id']);
        }
        if (! $payment->exists) {
            $payment->collected_by_representative_id = $this->representative($payment->organization_id, $data, $actor);
        }
    }

    /**
     * Representative who collected: the one named, else the user's own representative record, else none.
     *
     * @param  array<string, mixed>  $data
     */
    private function representative(int $organizationId, array $data, OrganizationMember $actor): ?int
    {
        if (! empty($data['representative_id'])) {
            $id = SalesRepresentative::query()->where('organization_id', $organizationId)->where('ulid', (string) $data['representative_id'])->value('id');
            if ($id === null) {
                throw ValidationException::withMessages(['representative_id' => 'The selected representative was not found.']);
            }

            return (int) $id;
        }

        return SalesScope::representativeIds($actor)[0] ?? null;
    }

    private function file(int $organizationId, string $ulid): int
    {
        $id = FileRecord::query()->where('organization_id', $organizationId)->where('ulid', $ulid)->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['slip_file_id' => 'The uploaded file was not found.']);
        }

        return (int) $id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveCheque(OrganizationMember $actor, CustomerPayment $payment, array $data): void
    {
        $cheque = CustomerCheque::query()->where('customer_payment_id', $payment->id)->first() ?? new CustomerCheque;
        if (! $cheque->exists) {
            $cheque->organization_id = $payment->organization_id;
            $cheque->customer_payment_id = $payment->id;
            $cheque->customer_id = $payment->customer_id;
            $cheque->status = ChequeStatus::Received;
        }
        $this->fillCheque($cheque, $data + ['received_date' => $payment->collection_date->toDateString()]);
        $cheque->amount = $payment->amount;
        $cheque->updated_by = (int) $actor->getAuthIdentifier();
        $this->saveOrDuplicate(fn () => $cheque->save());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillCheque(CustomerCheque $cheque, array $data): void
    {
        foreach (['cheque_number', 'bank_name', 'bank_branch', 'cheque_date', 'received_date'] as $key) {
            if (array_key_exists($key, $data)) {
                $cheque->{$key} = $data[$key];
            }
        }
        if ($cheque->getAttribute('cheque_number') === null || $cheque->getAttribute('bank_name') === null || $cheque->getAttribute('cheque_date') === null) {
            throw ValidationException::withMessages(['cheque' => 'Enter the cheque number, bank and cheque date.']);
        }
    }

    private function saveOrDuplicate(Closure $save): void
    {
        try {
            $save();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'uq_cpay_duplicate')) {
                throw new BusinessRuleViolation('A payment with this bank and transfer reference is already recorded.', 'DUPLICATE_TRANSFER_REFERENCE', ['reference' => ['This transfer reference is already recorded.']], 409);
            }
            if (str_contains($e->getMessage(), 'uq_cchq_active')) {
                throw new BusinessRuleViolation('This cheque is already recorded.', 'DUPLICATE_CHEQUE', ['cheque' => ['This bank and cheque number is already recorded.']], 409);
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(CustomerPayment $payment): array
    {
        return $payment->only(['number', 'method', 'amount', 'collection_date', 'reference', 'bank_name', 'status']);
    }
}
