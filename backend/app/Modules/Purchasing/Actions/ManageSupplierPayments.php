<?php

namespace App\Modules\Purchasing\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Purchasing\Enums\ChequeStatus;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\PaymentMethod;
use App\Modules\Purchasing\Enums\SupplierPaymentStatus;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Purchasing\Services\InvoiceSettlement;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Purchasing\Support\PurchaseAmounts;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Enums\LedgerEntryType;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use App\Modules\Suppliers\Services\SupplierLedger;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier payments and their allocation to invoices.
 *
 * draft -> approved -> posted (ledger debit through SupplierLedger::post()).
 * A cheque is not cash until it clears: its payment posts when the cheque is
 * cleared, a cheque that bounces before that never touches the ledger, and
 * one that bounces after clearing is reversed through SupplierLedger::reverse().
 *
 * Allocations: "planned" while the payment is unposted (they reserve the
 * invoice balance), "applied" once posted (the invoice settles), "released"
 * when undone. They are never deleted. A payment can never fund more than it
 * holds, an invoice never more than it owes (checked under row locks and by
 * database CHECK constraints). Whatever is not allocated stays an advance.
 */
final class ManageSupplierPayments
{
    public function __construct(
        private readonly PurchasingNumbers $numbers,
        private readonly StatusHistory $history,
        private readonly InvoiceSettlement $settlement,
        private readonly SupplierLedger $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, array $data): SupplierPayment
    {
        $organizationId = $actor->organizationId();
        $this->numbers->ensureSeries($organizationId, DocumentType::SupplierPayment);

        return DB::transaction(function () use ($actor, $data, $organizationId): SupplierPayment {
            $supplier = Supplier::query()->where('organization_id', $organizationId)->where('ulid', (string) $data['supplier_id'])->first();
            $account = $supplier === null ? null : SupplierAccount::query()->where('supplier_id', $supplier->id)->first();
            if ($supplier === null || $account === null) {
                throw ValidationException::withMessages(['supplier_id' => 'The selected supplier has no account to pay.']);
            }

            $payment = new SupplierPayment;
            $payment->organization_id = $organizationId;
            $payment->number = $this->numbers->next($organizationId, DocumentType::SupplierPayment);
            $payment->supplier_id = $supplier->id;
            $payment->currency_code = $account->currency_code;
            $payment->status = SupplierPaymentStatus::Draft;
            $payment->allocated_amount = '0.0000';
            $payment->created_by = (int) $actor->getAuthIdentifier();
            $this->fill($payment, $data, $account);
            $payment->save();

            $this->history->record(DocumentKind::SupplierPayment, $payment, 'created', null, $payment->status->value, null, $payment->created_by);
            $this->audit->record('supplier_payment.created', 'purchasing', $payment, [], $this->snapshot($payment));

            if (! empty($data['allocations'])) {
                $this->allocateLocked($actor, $payment, (array) $data['allocations']);
            }

            return $payment->refresh();
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, SupplierPayment $payment, array $data): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $data): SupplierPayment {
            $payment = $this->lock($payment);
            if ($payment->status !== SupplierPaymentStatus::Draft) {
                throw new BusinessRuleViolation('Only draft payments can be edited.', 'PAYMENT_LOCKED', status: 409);
            }
            $account = SupplierAccount::query()->where('supplier_id', $payment->supplier_id)->firstOrFail();
            $before = $this->snapshot($payment);
            $this->fill($payment, $data, $account);
            $payment->save();

            $this->audit->record('supplier_payment.updated', 'purchasing', $payment, $before, $this->snapshot($payment), [], (int) $actor->getAuthIdentifier());

            return $payment;
        });
    }

    /**
     * Allocates (part of) the payment to invoices. On a posted payment the
     * allocation settles the invoice immediately.
     *
     * @param  list<array{invoice_id: string, amount: string}>  $allocations
     */
    public function allocate(OrganizationMember $actor, SupplierPayment $payment, array $allocations): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $allocations): SupplierPayment {
            $payment = $this->lock($payment);

            return $this->allocateLocked($actor, $payment, $allocations);
        }, attempts: 3);
    }

    public function releaseAllocation(OrganizationMember $actor, SupplierPayment $payment, SupplierPaymentAllocation $allocation, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $allocation, $reason): SupplierPayment {
            $payment = $this->lock($payment);
            $allocation = SupplierPaymentAllocation::query()->lockForUpdate()->findOrFail($allocation->id);
            if ($allocation->supplier_payment_id !== $payment->id || $allocation->status === SupplierPaymentAllocation::RELEASED) {
                throw new BusinessRuleViolation('This allocation is not active.', 'ALLOCATION_NOT_ACTIVE', status: 409);
            }
            if ($allocation->status === SupplierPaymentAllocation::APPLIED) {
                throw new BusinessRuleViolation('An applied allocation is undone by reversing the payment.', 'ALLOCATION_APPLIED', status: 409);
            }
            $this->release($payment, $allocation, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->record('supplier_payment.allocation_released', 'purchasing', $payment, [], ['allocation' => $allocation->ulid, 'amount' => $allocation->amount, 'reason' => $reason]);

            return $payment->refresh();
        });
    }

    public function approve(OrganizationMember $actor, SupplierPayment $payment): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment): SupplierPayment {
            $payment = $this->lock($payment);
            $payment->status->assertCanTransitionTo(SupplierPaymentStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($payment->created_by === $actorId) {
                throw new BusinessRuleViolation('A payment must be approved by someone other than the person who created it.', 'SELF_APPROVAL', [], 403);
            }
            $payment->status = SupplierPaymentStatus::Approved;
            $payment->approved_by = $actorId;
            $payment->approved_at = now();
            $payment->save();

            $this->history->record(DocumentKind::SupplierPayment, $payment, 'approved', SupplierPaymentStatus::Draft->value, $payment->status->value, null, $actorId);
            $this->audit->recordUpdate('supplier_payment.approved', 'purchasing', $payment);

            return $payment;
        });
    }

    public function cancel(OrganizationMember $actor, SupplierPayment $payment, ?string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): SupplierPayment {
            $payment = $this->lock($payment);
            $payment->status->assertCanTransitionTo(SupplierPaymentStatus::Cancelled);

            return $this->cancelLocked($actor, $payment, $reason ?? 'Cancelled', 'cancelled');
        });
    }

    /**
     * Posts a payment that is not a cheque. A cheque posts when it clears.
     */
    public function post(OrganizationMember $actor, SupplierPayment $payment): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment): SupplierPayment {
            $payment = $this->lock($payment);
            $this->assertPostable($payment);
            if ($payment->method === PaymentMethod::Cheque) {
                throw new BusinessRuleViolation('A cheque is not cash until it clears. Record the clearance instead.', 'CHEQUE_NOT_CLEARED', status: 409);
            }

            return $this->postLocked($actor, $payment);
        }, attempts: 3);
    }

    public function depositCheque(OrganizationMember $actor, SupplierPayment $payment): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment): SupplierPayment {
            $payment = $this->lockCheque($payment);
            if ($payment->status !== SupplierPaymentStatus::Approved) {
                throw new BusinessRuleViolation('The cheque payment must be approved first.', 'PAYMENT_NOT_APPROVED', status: 409);
            }

            return $this->moveCheque($actor, $payment, ChequeStatus::Deposited, null);
        });
    }

    /**
     * Cheque cleared: the payment posts to the ledger in the same transaction.
     */
    public function clearCheque(OrganizationMember $actor, SupplierPayment $payment): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment): SupplierPayment {
            $payment = $this->lockCheque($payment);
            $payment->cheque_status->assertCanTransitionTo(ChequeStatus::Cleared);
            $this->assertPostable($payment);
            $this->moveCheque($actor, $payment, ChequeStatus::Cleared, null);

            return $this->postLocked($actor, $payment->refresh());
        }, attempts: 3);
    }

    /**
     * Cheque returned unpaid. Before clearing nothing was posted, so the
     * payment is cancelled and its reservations released; after clearing the
     * ledger entry is reversed and the invoices reopen. Either way the payment stays on record.
     */
    public function bounceCheque(OrganizationMember $actor, SupplierPayment $payment, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): SupplierPayment {
            $payment = $this->lockCheque($payment);
            $payment->cheque_status->assertCanTransitionTo(ChequeStatus::Bounced);

            if ($payment->status === SupplierPaymentStatus::Posted) {
                $this->reverseLocked($actor, $payment, "Cheque bounced: {$reason}");
            } else {
                $this->cancelLocked($actor, $payment, "Cheque bounced: {$reason}", 'cheque_bounced');
            }
            $payment->refresh();

            return $this->moveCheque($actor, $payment, ChequeStatus::Bounced, $reason);
        }, attempts: 3);
    }

    public function cancelCheque(OrganizationMember $actor, SupplierPayment $payment, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): SupplierPayment {
            $payment = $this->lockCheque($payment);
            $payment->cheque_status->assertCanTransitionTo(ChequeStatus::Cancelled);
            if ($payment->status === SupplierPaymentStatus::Posted) {
                throw new BusinessRuleViolation('A cleared cheque cannot be cancelled.', 'CHEQUE_CLEARED', status: 409);
            }
            $this->cancelLocked($actor, $payment, "Cheque cancelled: {$reason}", 'cheque_cancelled');

            return $this->moveCheque($actor, $payment->refresh(), ChequeStatus::Cancelled, $reason);
        });
    }

    /**
     * Reverses a posted (non-cheque) payment: the ledger entry is reversed, allocations released, invoices reopen.
     */
    public function reverse(OrganizationMember $actor, SupplierPayment $payment, string $reason): SupplierPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): SupplierPayment {
            $payment = $this->lock($payment);
            if ($payment->status === SupplierPaymentStatus::Reversed) {
                throw new BusinessRuleViolation('This payment has already been reversed.', 'ALREADY_REVERSED', status: 409);
            }
            $payment->status->assertCanTransitionTo(SupplierPaymentStatus::Reversed);
            if ($payment->method === PaymentMethod::Cheque) {
                throw new BusinessRuleViolation('A cheque payment is undone by recording that the cheque bounced.', 'USE_CHEQUE_BOUNCE', status: 409);
            }

            return $this->reverseLocked($actor, $payment, $reason);
        }, attempts: 3);
    }

    // ---------------------------------------------------------------- core

    private function postLocked(OrganizationMember $actor, SupplierPayment $payment): SupplierPayment
    {
        $this->assertPostable($payment);
        BusinessDates::assertNotFuture($payment->organization_id, $payment->payment_date->toDateString(), 'payment_date');

        // Lock the invoices the payment is allocated to (ascending id), then the account (in the ledger).
        $allocations = SupplierPaymentAllocation::query()
            ->where('supplier_payment_id', $payment->id)->where('status', SupplierPaymentAllocation::PLANNED)->orderBy('id')->lockForUpdate()->get();
        $invoices = SupplierInvoice::query()->whereIn('id', $allocations->pluck('supplier_invoice_id')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $account = SupplierAccount::query()->where('supplier_id', $payment->supplier_id)->firstOrFail();
        $entry = $this->ledger->post(
            $account,
            LedgerEntryType::Payment,
            Amounts::parse($payment->amount, $payment->currency_code),
            'supplier_payment',
            $payment->id,
            $payment->payment_date,
            $actor,
            $payment->number,
            "Supplier payment {$payment->number}",
        );

        foreach ($allocations as $allocation) {
            /** @var SupplierInvoice $invoice */
            $invoice = $invoices->get($allocation->supplier_invoice_id);
            $this->settlement->apply($invoice, BigDecimal::of($allocation->amount));
            $allocation->status = SupplierPaymentAllocation::APPLIED;
            $allocation->applied_at = now();
            $allocation->save();
        }

        $from = $payment->status->value;
        $payment->status = SupplierPaymentStatus::Posted;
        $payment->posted_by = (int) $actor->getAuthIdentifier();
        $payment->posted_at = now();
        $payment->ledger_entry_id = $entry->id;
        $payment->save();

        $this->history->record(DocumentKind::SupplierPayment, $payment, 'posted', $from, $payment->status->value, null, $payment->posted_by);
        $this->audit->recordUpdate('supplier_payment.posted', 'purchasing', $payment, ['ledger_entry' => $entry->ulid, 'allocations' => $allocations->count()]);

        return $payment;
    }

    private function reverseLocked(OrganizationMember $actor, SupplierPayment $payment, string $reason): SupplierPayment
    {
        $allocations = SupplierPaymentAllocation::query()
            ->where('supplier_payment_id', $payment->id)->whereIn('status', [SupplierPaymentAllocation::APPLIED, SupplierPaymentAllocation::PLANNED])->orderBy('id')->lockForUpdate()->get();
        $invoices = SupplierInvoice::query()->whereIn('id', $allocations->pluck('supplier_invoice_id')->unique()->sort()->values())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $original = SupplierLedgerEntry::query()->findOrFail($payment->ledger_entry_id);
        $reversal = $this->ledger->reverse($original, 'supplier_payment', $payment->id, now(), $actor, "Reversal of {$payment->number}: {$reason}");

        foreach ($allocations as $allocation) {
            if ($allocation->status === SupplierPaymentAllocation::APPLIED) {
                $this->settlement->apply($invoices->get($allocation->supplier_invoice_id), BigDecimal::of($allocation->amount)->negated());
            }
            $allocation->status = SupplierPaymentAllocation::RELEASED;
            $allocation->released_at = now();
            $allocation->release_reason = mb_substr($reason, 0, 500);
            $allocation->save();
        }

        $payment->status = SupplierPaymentStatus::Reversed;
        $payment->status_reason = $reason;
        $payment->reversed_by = (int) $actor->getAuthIdentifier();
        $payment->reversed_at = now();
        $payment->reversal_ledger_entry_id = $reversal->id;
        $payment->allocated_amount = '0.0000';
        $payment->save();

        $this->history->record(DocumentKind::SupplierPayment, $payment, 'reversed', SupplierPaymentStatus::Posted->value, $payment->status->value, $reason, $payment->reversed_by);
        $this->audit->recordUpdate('supplier_payment.reversed', 'purchasing', $payment, ['reason' => $reason, 'reversal_entry' => $reversal->ulid, 'released_allocations' => $allocations->count()]);

        return $payment;
    }

    private function cancelLocked(OrganizationMember $actor, SupplierPayment $payment, string $reason, string $action): SupplierPayment
    {
        $payment->status->assertCanTransitionTo(SupplierPaymentStatus::Cancelled);
        $allocations = SupplierPaymentAllocation::query()->where('supplier_payment_id', $payment->id)->where('status', SupplierPaymentAllocation::PLANNED)->orderBy('id')->lockForUpdate()->get();
        foreach ($allocations as $allocation) {
            $allocation->status = SupplierPaymentAllocation::RELEASED;
            $allocation->released_at = now();
            $allocation->release_reason = mb_substr($reason, 0, 500);
            $allocation->save();
        }

        $from = $payment->status->value;
        $payment->status = SupplierPaymentStatus::Cancelled;
        $payment->status_reason = $reason;
        $payment->allocated_amount = '0.0000';
        $payment->save();

        $this->history->record(DocumentKind::SupplierPayment, $payment, $action, $from, $payment->status->value, $reason, (int) $actor->getAuthIdentifier());
        $this->audit->recordUpdate('supplier_payment.'.$action, 'purchasing', $payment, ['reason' => $reason]);

        return $payment;
    }

    private function moveCheque(OrganizationMember $actor, SupplierPayment $payment, ChequeStatus $to, ?string $reason): SupplierPayment
    {
        $payment->cheque_status->assertCanTransitionTo($to);
        $from = $payment->cheque_status->value;
        $payment->cheque_status = $to;
        $payment->cheque_status_reason = $reason;
        $payment->save();

        $this->history->record(DocumentKind::SupplierPayment, $payment, 'cheque_'.$to->value, $from, $to->value, $reason, (int) $actor->getAuthIdentifier());
        $this->audit->recordUpdate('supplier_payment.cheque_'.$to->value, 'purchasing', $payment, ['reason' => $reason, 'from' => $from]);

        return $payment;
    }

    /**
     * @param  list<array{invoice_id: string, amount: string}>  $allocations
     */
    private function allocateLocked(OrganizationMember $actor, SupplierPayment $payment, array $allocations): SupplierPayment
    {
        if (! in_array($payment->status, [SupplierPaymentStatus::Draft, SupplierPaymentStatus::Approved, SupplierPaymentStatus::Posted], true)
            || in_array($payment->cheque_status, [ChequeStatus::Bounced, ChequeStatus::Cancelled], true)) {
            throw new BusinessRuleViolation('Allocations can no longer be added to this payment.', 'PAYMENT_CLOSED', status: 409);
        }
        if ($allocations === []) {
            throw ValidationException::withMessages(['allocations' => 'Add at least one allocation.']);
        }

        $ulids = collect($allocations)->pluck('invoice_id')->map(fn ($v) => (string) $v);
        $invoices = SupplierInvoice::query()
            ->where('organization_id', $payment->organization_id)->where('supplier_id', $payment->supplier_id)
            ->whereIn('ulid', $ulids)->orderBy('id')->lockForUpdate()->get()->keyBy('ulid');

        $posted = $payment->status === SupplierPaymentStatus::Posted;
        $total = BigDecimal::zero();
        $perInvoice = [];
        foreach ($allocations as $index => $input) {
            $field = "allocations.{$index}";
            /** @var SupplierInvoice|null $invoice */
            $invoice = $invoices->get((string) $input['invoice_id']);
            if ($invoice === null) {
                throw ValidationException::withMessages(["{$field}.invoice_id" => 'The invoice does not exist for this supplier.']);
            }
            if ($invoice->currency_code !== $payment->currency_code) {
                throw new BusinessRuleViolation('The invoice and the payment are in different currencies.', 'CURRENCY_MISMATCH', ["{$field}.invoice_id" => ['Currency mismatch.']]);
            }
            $this->settlement->assertPayable($invoice);
            $amount = BigDecimal::of((string) $input['amount']);
            if (! $amount->isPositive() || $amount->strippedOfTrailingZeros()->getScale() > 4) {
                throw ValidationException::withMessages(["{$field}.amount" => 'Enter an amount greater than zero with at most 4 decimals.']);
            }
            $perInvoice[$invoice->id] = ($perInvoice[$invoice->id] ?? BigDecimal::zero())->plus($amount);
            if ($perInvoice[$invoice->id]->isGreaterThan($this->settlement->available($invoice))) {
                throw new BusinessRuleViolation(
                    "Invoice {$invoice->internal_reference} has only {$this->settlement->available($invoice)} left to pay.",
                    'ALLOCATION_EXCEEDS_INVOICE',
                    ["{$field}.amount" => ['This exceeds the invoice balance.']],
                    422,
                );
            }
            $total = $total->plus($amount);

            $row = new SupplierPaymentAllocation(['amount' => (string) $amount->toScale(4), 'status' => $posted ? SupplierPaymentAllocation::APPLIED : SupplierPaymentAllocation::PLANNED]);
            $row->organization_id = $payment->organization_id;
            $row->supplier_payment_id = $payment->id;
            $row->supplier_invoice_id = $invoice->id;
            $row->allocated_by = (int) $actor->getAuthIdentifier();
            $row->applied_at = $posted ? now() : null;
            $row->save();
            if ($posted) {
                $this->settlement->apply($invoice, $amount);
            }
        }

        if ($total->isGreaterThan($payment->unallocated())) {
            throw new BusinessRuleViolation(
                "The payment has only {$payment->unallocated()} left to allocate.",
                'ALLOCATION_EXCEEDS_PAYMENT',
                ['allocations' => ['The allocations exceed the payment amount.']],
            );
        }
        $payment->allocated_amount = (string) BigDecimal::of($payment->allocated_amount)->plus($total)->toScale(4);
        $payment->save();

        $this->audit->record('supplier_payment.allocated', 'purchasing', $payment, [], [
            'allocated' => (string) $total->toScale(4),
            'unallocated' => (string) $payment->unallocated()->toScale(4),
            'invoices' => $invoices->keys()->all(),
        ], [], (int) $actor->getAuthIdentifier());

        return $payment;
    }

    private function release(SupplierPayment $payment, SupplierPaymentAllocation $allocation, string $reason, int $actorId): void
    {
        $allocation->status = SupplierPaymentAllocation::RELEASED;
        $allocation->released_at = now();
        $allocation->release_reason = mb_substr($reason, 0, 500);
        $allocation->save();
        $payment->allocated_amount = (string) BigDecimal::of($payment->allocated_amount)->minus($allocation->amount)->toScale(4);
        $payment->save();
    }

    private function assertPostable(SupplierPayment $payment): void
    {
        if ($payment->status === SupplierPaymentStatus::Posted || $payment->status === SupplierPaymentStatus::Reversed) {
            throw new BusinessRuleViolation('This payment has already been posted.', 'PAYMENT_ALREADY_POSTED', status: 409);
        }
        $payment->status->assertCanTransitionTo(SupplierPaymentStatus::Posted);
    }

    private function lock(SupplierPayment $payment): SupplierPayment
    {
        return SupplierPayment::query()->lockForUpdate()->findOrFail($payment->id);
    }

    private function lockCheque(SupplierPayment $payment): SupplierPayment
    {
        $payment = $this->lock($payment);
        if ($payment->method !== PaymentMethod::Cheque || $payment->cheque_status === null) {
            throw new BusinessRuleViolation('This payment is not a cheque.', 'NOT_A_CHEQUE', status: 409);
        }

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(SupplierPayment $payment, array $data, SupplierAccount $account): void
    {
        $method = PaymentMethod::from((string) $data['method']);
        if (isset($data['currency_code']) && $data['currency_code'] !== $account->currency_code) {
            throw new BusinessRuleViolation("This supplier is paid in {$account->currency_code}.", 'CURRENCY_MISMATCH', ['currency_code' => ["Use {$account->currency_code}."]]);
        }
        BusinessDates::assertNotFuture($payment->organization_id, (string) $data['payment_date'], 'payment_date');
        $amount = BigDecimal::of((string) $data['amount']);
        if (! $amount->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'The amount must be greater than zero.']);
        }
        if ($payment->exists && $amount->isLessThan($payment->allocated_amount)) {
            throw ValidationException::withMessages(['amount' => 'The amount cannot be below what is already allocated.']);
        }
        if ($method === PaymentMethod::Cheque) {
            if (trim((string) ($data['cheque_number'] ?? '')) === '' || empty($data['cheque_date'])) {
                throw ValidationException::withMessages(['cheque_number' => 'A cheque payment needs the cheque number and date.']);
            }
        }

        $payment->method = $method;
        $payment->payment_date = Carbon::parse((string) $data['payment_date']);
        $payment->amount = PurchaseAmounts::str($amount);
        $payment->bank_account_reference = $data['bank_account_reference'] ?? null;
        $payment->transaction_reference = $data['transaction_reference'] ?? null;
        $payment->cheque_number = $method === PaymentMethod::Cheque ? $data['cheque_number'] : null;
        $payment->cheque_date = $method === PaymentMethod::Cheque ? $data['cheque_date'] : null;
        $payment->cheque_status = $method === PaymentMethod::Cheque ? ($payment->cheque_status ?? ChequeStatus::Pending) : null;
        $payment->notes = $data['notes'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SupplierPayment $payment): array
    {
        // Bank details are never written to the audit log.
        return [
            'number' => $payment->number,
            'supplier_id' => $payment->supplier_id,
            'payment_date' => $payment->payment_date->toDateString(),
            'currency' => $payment->currency_code,
            'amount' => $payment->amount,
            'method' => $payment->method->value,
            'transaction_reference' => $payment->transaction_reference,
        ];
    }
}
