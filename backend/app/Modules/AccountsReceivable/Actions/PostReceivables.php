<?php

namespace App\Modules\AccountsReceivable\Actions;

use App\Modules\AccountsReceivable\Enums\EntryType;
use App\Modules\AccountsReceivable\Models\CustomerAllocation;
use App\Modules\AccountsReceivable\Models\CustomerCreditPosting;
use App\Modules\AccountsReceivable\Models\InvoiceReceivable;
use App\Modules\AccountsReceivable\Services\InvoiceSettlement;
use App\Modules\AccountsReceivable\Services\ReceivableLedger;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\CustomerReturns\Enums\CreditNoteStatus;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Sales\Enums\SalesInvoiceStatus;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Financial posting of sales invoices and customer credit notes into the
 * customer subledger. Idempotent: a document posts once (financial_posting_status
 * on the document, plus the ledger's unique source key).
 *
 * Lock order: sales document -> receivable account (ledger) -> invoice receivables (ascending id).
 */
final class PostReceivables
{
    public const PENDING = 'pending_ar_integration';

    public const POSTED = 'posted';

    public const REVERSED = 'reversed';

    public function __construct(
        private readonly ReceivableLedger $ledger,
        private readonly InvoiceSettlement $settlement,
        private readonly AuditLogger $audit,
    ) {}

    public function postInvoice(OrganizationMember $actor, SalesInvoice $invoice): InvoiceReceivable
    {
        return DB::transaction(function () use ($actor, $invoice): InvoiceReceivable {
            $invoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->assertSameOrganization($actor, $invoice->organization_id);
            if ($invoice->status !== SalesInvoiceStatus::Issued) {
                throw new BusinessRuleViolation('Only issued invoices can be posted to receivables.', 'INVOICE_NOT_ISSUED', status: 409);
            }
            if ($invoice->financial_posting_status !== self::PENDING) {
                throw new BusinessRuleViolation('This invoice has already been posted to receivables.', 'INVOICE_ALREADY_POSTED', status: 409);
            }
            $customer = Customer::query()->findOrFail($invoice->customer_id);
            if (! BigDecimal::of($invoice->total)->isPositive()) {
                throw new BusinessRuleViolation('An invoice with no value creates no receivable.', 'INVOICE_NO_VALUE', status: 409);
            }
            $dueDate = ($invoice->due_date ?? $invoice->invoice_date)->toDateString();

            $entry = $this->ledger->post(
                $customer, EntryType::SalesInvoice, $invoice->total, $invoice->currency_code, 'sales_invoice', $invoice->id,
                Carbon::parse($invoice->invoice_date->toDateString()), $actor,
                [
                    'number' => $invoice->number, 'due_date' => $dueDate, 'description' => "Sales invoice {$invoice->number}",
                    'sales_representative_id' => $invoice->sales_representative_id, 'branch_id' => $invoice->branch_id,
                    'posting_date' => BusinessDates::today($invoice->organization_id),
                ],
            );

            $row = new InvoiceReceivable([
                'organization_id' => $invoice->organization_id,
                'branch_id' => $invoice->branch_id,
                'customer_id' => $customer->id,
                'sales_invoice_id' => $invoice->id,
                'entry_id' => $entry->id,
                'sales_representative_id' => $invoice->sales_representative_id,
                'number' => $invoice->number,
                'currency_code' => $invoice->currency_code,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'due_date' => $dueDate,
                'total' => $invoice->total,
            ]);
            $row->save();

            DB::table('sales_invoices')->where('id', $invoice->id)->update(['financial_posting_status' => self::POSTED, 'updated_at' => now()]);
            $this->audit->record('receivable.invoice_posted', 'accounts_receivable', $customer, [], ['invoice' => $invoice->number, 'amount' => $invoice->total, 'due_date' => $dueDate], ['entry' => $entry->ulid], (int) $actor->getAuthIdentifier());

            return $row;
        }, attempts: 3);
    }

    /** Posts every issued, unposted invoice (oldest first); returns how many were posted. */
    public function postAllPending(OrganizationMember $actor): int
    {
        $ids = SalesInvoice::query()
            ->where('organization_id', $actor->organizationId())
            ->where('status', SalesInvoiceStatus::Issued)
            ->where('financial_posting_status', self::PENDING)
            ->orderBy('id')->pluck('id');
        $posted = 0;
        foreach ($ids as $id) {
            try {
                $this->postInvoice($actor, SalesInvoice::query()->findOrFail($id));
                $posted++;
            } catch (BusinessRuleViolation) {
                // skipped invoices remain pending and are reported by the pending list
            }
        }

        return $posted;
    }

    /** Reverses an unsettled invoice posting so the invoice can be cancelled in Sales. */
    public function reverseInvoice(OrganizationMember $actor, SalesInvoice $invoice, string $reason): void
    {
        DB::transaction(function () use ($actor, $invoice, $reason): void {
            $invoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->assertSameOrganization($actor, $invoice->organization_id);
            if ($invoice->financial_posting_status !== self::POSTED) {
                throw new BusinessRuleViolation('This invoice is not posted to receivables.', 'INVOICE_NOT_POSTED', status: 409);
            }
            $customer = Customer::query()->findOrFail($invoice->customer_id);
            $this->ledger->accountFor($customer);
            $row = InvoiceReceivable::query()->where('sales_invoice_id', $invoice->id)->lockForUpdate()->firstOrFail();
            $active = CustomerAllocation::query()->where('invoice_receivable_id', $row->id)->where('status', '!=', CustomerAllocation::RELEASED)->exists();
            if ($active || BigDecimal::of($row->settled_amount)->plus($row->reserved_amount)->isPositive()) {
                throw new BusinessRuleViolation('Payments or credits are allocated to this invoice; reverse those first.', 'INVOICE_HAS_ALLOCATIONS', status: 409);
            }
            $this->ledger->reverse($row->entry()->firstOrFail(), 'sales_invoice_reversal', $invoice->id, Carbon::now(), $actor, $reason);
            DB::table('sales_invoices')->where('id', $invoice->id)->update(['financial_posting_status' => self::REVERSED, 'updated_at' => now()]);
            $this->audit->record('receivable.invoice_reversed', 'accounts_receivable', $customer, [], ['invoice' => $invoice->number, 'reason' => $reason], [], (int) $actor->getAuthIdentifier());
        });
    }

    public function postCreditNote(OrganizationMember $actor, CustomerCreditNote $note): CustomerCreditPosting
    {
        return DB::transaction(function () use ($actor, $note): CustomerCreditPosting {
            $note = CustomerCreditNote::query()->lockForUpdate()->findOrFail($note->id);
            $this->assertSameOrganization($actor, $note->organization_id);
            if ($note->status !== CreditNoteStatus::Issued) {
                throw new BusinessRuleViolation('Only issued credit notes can be posted to receivables.', 'CREDIT_NOTE_NOT_ISSUED', status: 409);
            }
            if ($note->financial_posting_status !== self::PENDING) {
                throw new BusinessRuleViolation('This credit note has already been posted to receivables.', 'CREDIT_NOTE_ALREADY_POSTED', status: 409);
            }
            if ((int) $actor->getAuthIdentifier() === (int) $note->issued_by) {
                throw new BusinessRuleViolation('A credit note must be posted by someone other than the person who issued it.', 'SELF_APPROVAL', [], 403);
            }
            $customer = Customer::query()->findOrFail($note->customer_id);
            if (! BigDecimal::of($note->total)->isPositive()) {
                throw new BusinessRuleViolation('A credit note with no value creates no receivable adjustment.', 'CREDIT_NOTE_NO_VALUE', status: 409);
            }
            $invoiceRow = InvoiceReceivable::query()->where('sales_invoice_id', $note->sales_invoice_id)->first();
            if ($invoiceRow === null) {
                throw new BusinessRuleViolation('The original invoice has not been posted to receivables yet.', 'INVOICE_NOT_POSTED', status: 409);
            }

            $entry = $this->ledger->post(
                $customer, EntryType::CreditNote, $note->total, $note->currency_code, 'customer_credit_note', $note->id,
                Carbon::parse($note->credit_date->toDateString()), $actor,
                [
                    'number' => $note->number, 'description' => "Credit note {$note->number}",
                    'sales_representative_id' => $note->sales_representative_id, 'branch_id' => $note->branch_id,
                    'posting_date' => BusinessDates::today($note->organization_id),
                ],
            );

            $posting = new CustomerCreditPosting([
                'organization_id' => $note->organization_id,
                'branch_id' => $note->branch_id,
                'customer_id' => $customer->id,
                'customer_credit_note_id' => $note->id,
                'sales_invoice_id' => $note->sales_invoice_id,
                'currency_code' => $note->currency_code,
                'amount' => $note->total,
                'allocated_amount' => '0.0000',
                'status' => CustomerCreditPosting::POSTED,
                'ledger_entry_id' => $entry->id,
                'posted_by' => (int) $actor->getAuthIdentifier(),
                'posted_at' => now(),
            ]);
            $posting->save();

            // Apply to the invoice the note was raised against, as far as that invoice still owes.
            $locked = $this->settlement->lock([$invoiceRow->id])->get($invoiceRow->id);
            $apply = BigDecimal::min($note->total, $locked->allocatable());
            if ($apply->isPositive()) {
                $this->applyCredit($actor, $posting, $locked, (string) $apply->toScale(4));
            }

            DB::table('customer_credit_notes')->where('id', $note->id)->update(['financial_posting_status' => self::POSTED, 'updated_at' => now()]);
            $this->audit->record('receivable.credit_note_posted', 'accounts_receivable', $customer, [], ['credit_note' => $note->number, 'amount' => $note->total, 'applied' => $posting->allocated_amount], ['entry' => $entry->ulid], (int) $actor->getAuthIdentifier());

            return $posting->refresh();
        }, attempts: 3);
    }

    public function reverseCreditPosting(OrganizationMember $actor, CustomerCreditPosting $posting, string $reason): CustomerCreditPosting
    {
        return DB::transaction(function () use ($actor, $posting, $reason): CustomerCreditPosting {
            $posting = CustomerCreditPosting::query()->lockForUpdate()->findOrFail($posting->id);
            $this->assertSameOrganization($actor, $posting->organization_id);
            if ($posting->status !== CustomerCreditPosting::POSTED) {
                throw new BusinessRuleViolation('This credit posting has already been reversed.', 'CREDIT_POSTING_REVERSED', status: 409);
            }
            $customer = Customer::query()->findOrFail($posting->customer_id);
            $this->ledger->accountFor($customer);
            $allocations = CustomerAllocation::query()->where('customer_credit_posting_id', $posting->id)->where('status', '!=', CustomerAllocation::RELEASED)->orderBy('invoice_receivable_id')->lockForUpdate()->get();
            $invoices = $this->settlement->lock($allocations->pluck('invoice_receivable_id')->unique()->all());
            foreach ($allocations as $allocation) {
                $this->settlement->releaseSettled($invoices->get($allocation->invoice_receivable_id), $allocation->amount);
                $allocation->status = CustomerAllocation::RELEASED;
                $allocation->released_at = now();
                $allocation->released_by = (int) $actor->getAuthIdentifier();
                $allocation->release_reason = 'Credit posting reversed: '.$reason;
                $allocation->save();
            }
            $reversal = $this->ledger->reverse($posting->ledgerEntry(), 'customer_credit_note_reversal', $posting->customer_credit_note_id, Carbon::now(), $actor, $reason);
            $posting->status = CustomerCreditPosting::REVERSED;
            $posting->status_reason = $reason;
            $posting->allocated_amount = '0.0000';
            $posting->reversal_entry_id = $reversal->id;
            $posting->reversed_by = (int) $actor->getAuthIdentifier();
            $posting->reversed_at = now();
            $posting->save();
            DB::table('customer_credit_notes')->where('id', $posting->customer_credit_note_id)->update(['financial_posting_status' => self::REVERSED, 'updated_at' => now()]);
            $this->audit->record('receivable.credit_note_reversed', 'accounts_receivable', $customer, [], ['credit_posting' => $posting->ulid, 'reason' => $reason], [], (int) $actor->getAuthIdentifier());

            return $posting;
        });
    }

    /**
     * Applies (part of) a posted credit to invoices. Optional; the rest stays an unallocated customer credit.
     *
     * @param  list<array{invoice_id: string, amount: string}>  $allocations
     */
    public function allocateCredit(OrganizationMember $actor, CustomerCreditPosting $posting, array $allocations): CustomerCreditPosting
    {
        return DB::transaction(function () use ($actor, $posting, $allocations): CustomerCreditPosting {
            $posting = CustomerCreditPosting::query()->lockForUpdate()->findOrFail($posting->id);
            $this->assertSameOrganization($actor, $posting->organization_id);
            if ($posting->status !== CustomerCreditPosting::POSTED) {
                throw new BusinessRuleViolation('Only posted credits can be allocated.', 'CREDIT_POSTING_NOT_ACTIVE', status: 409);
            }
            $rows = InvoiceReceivable::query()->where('organization_id', $posting->organization_id)->whereIn('sales_invoice_id', SalesInvoice::query()->select('id')->whereIn('ulid', array_column($allocations, 'invoice_id')))->get()->keyBy(fn ($r) => $r->sales_invoice_id);
            $invoices = $this->settlement->lock($rows->pluck('id')->all());
            $bySalesUlid = SalesInvoice::query()->whereIn('ulid', array_column($allocations, 'invoice_id'))->pluck('id', 'ulid');
            $seen = [];
            foreach ($allocations as $index => $line) {
                $salesId = $bySalesUlid->get($line['invoice_id']);
                $row = $salesId === null ? null : $rows->get($salesId);
                $row = $row === null ? null : $invoices->get($row->id);
                if ($row === null || $row->customer_id !== $posting->customer_id || $row->currency_code !== $posting->currency_code) {
                    throw new BusinessRuleViolation('The invoice is not an open receivable of this customer.', 'INVOICE_NOT_ALLOCATABLE', ["allocations.{$index}.invoice_id" => ['Not an open invoice of this customer.']]);
                }
                if (isset($seen[$row->id])) {
                    throw new BusinessRuleViolation('The same invoice appears twice.', 'ALLOCATION_DUPLICATE', ["allocations.{$index}.invoice_id" => ['Duplicate invoice.']]);
                }
                $seen[$row->id] = true;
                $amount = (string) BigDecimal::of($line['amount'])->toScale(4);
                if (! BigDecimal::of($amount)->isPositive()) {
                    throw new BusinessRuleViolation('The amount must be greater than zero.', 'AMOUNT_INVALID', ["allocations.{$index}.amount" => ['Enter an amount above zero.']]);
                }
                if (BigDecimal::of($amount)->isGreaterThan($posting->unallocated())) {
                    throw new BusinessRuleViolation("Only {$posting->unallocated()} of this credit is left to allocate.", 'ALLOCATION_EXCEEDS_CREDIT', ["allocations.{$index}.amount" => ['More than the unallocated credit.']], 409);
                }
                $this->applyCredit($actor, $posting, $row, $amount);
                $posting->refresh();
            }

            return $posting;
        }, attempts: 3);
    }

    private function applyCredit(OrganizationMember $actor, CustomerCreditPosting $posting, InvoiceReceivable $invoice, string $amount): void
    {
        $this->settlement->settleDirect($invoice, $amount);
        $allocation = new CustomerAllocation([
            'organization_id' => $posting->organization_id,
            'customer_id' => $posting->customer_id,
            'customer_credit_posting_id' => $posting->id,
            'invoice_receivable_id' => $invoice->id,
            'amount' => $amount,
            'status' => CustomerAllocation::APPLIED,
            'allocated_by' => (int) $actor->getAuthIdentifier(),
            'applied_at' => now(),
        ]);
        $allocation->save();
        $posting->allocated_amount = (string) BigDecimal::of($posting->allocated_amount)->plus($amount)->toScale(4);
        $posting->save();
    }

    private function assertSameOrganization(OrganizationMember $actor, int $organizationId): void
    {
        if ($actor->organizationId() !== $organizationId) {
            throw new BusinessRuleViolation('Not found.', 'NOT_FOUND', [], 404);
        }
    }
}
