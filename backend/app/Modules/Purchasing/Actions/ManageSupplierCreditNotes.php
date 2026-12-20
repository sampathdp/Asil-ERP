<?php

namespace App\Modules\Purchasing\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Purchasing\Enums\CreditNoteReason;
use App\Modules\Purchasing\Enums\CreditNoteStatus;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Purchasing\Models\SupplierCreditNoteLine;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierInvoiceLine;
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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier credit notes: financial corrections only (price, quantity,
 * discount, invoice). A credit note never changes inventory; goods returned
 * to a supplier are a later stage.
 *
 * draft -> pending approval -> approved -> posted (ledger debit) -> reversed.
 * A credit note linked to an invoice reduces that invoice's balance when
 * posted (never below zero); an unlinked one stays a credit on the account.
 */
final class ManageSupplierCreditNotes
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
    public function create(OrganizationMember $actor, array $data): SupplierCreditNote
    {
        $organizationId = $actor->organizationId();
        $this->numbers->ensureSeries($organizationId, DocumentType::SupplierCreditNote);

        try {
            return DB::transaction(function () use ($actor, $data, $organizationId): SupplierCreditNote {
                $note = new SupplierCreditNote;
                $note->organization_id = $organizationId;
                $note->number = $this->numbers->next($organizationId, DocumentType::SupplierCreditNote);
                $note->status = CreditNoteStatus::Draft;
                $note->applied_amount = '0.0000';
                $note->created_by = (int) $actor->getAuthIdentifier();
                $this->fill($note, $data);
                $note->save();
                $this->replaceLines($note, $data);

                $this->history->record(DocumentKind::SupplierCreditNote, $note, 'created', null, $note->status->value, null, $note->created_by);
                $this->audit->record('supplier_credit_note.created', 'purchasing', $note, [], $this->snapshot($note));

                return $note;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate((string) $data['credit_note_number']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, SupplierCreditNote $note, array $data): SupplierCreditNote
    {
        try {
            return DB::transaction(function () use ($actor, $note, $data): SupplierCreditNote {
                $note = $this->lock($note);
                if (! $note->status->isEditable()) {
                    throw new BusinessRuleViolation('Only draft or rejected credit notes can be edited.', 'CREDIT_NOTE_LOCKED', status: 409);
                }
                $before = $this->snapshot($note);
                $this->fill($note, $data);
                $note->save();
                $this->replaceLines($note, $data);

                $this->audit->record('supplier_credit_note.updated', 'purchasing', $note, $before, $this->snapshot($note->refresh()), [], (int) $actor->getAuthIdentifier());

                return $note;
            });
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicate((string) $data['credit_note_number']);
        }
    }

    public function submit(OrganizationMember $actor, SupplierCreditNote $note): SupplierCreditNote
    {
        return $this->move($actor, $note, CreditNoteStatus::PendingApproval, 'submitted', function (SupplierCreditNote $n) use ($actor): void {
            $n->submitted_by = (int) $actor->getAuthIdentifier();
        });
    }

    public function approve(OrganizationMember $actor, SupplierCreditNote $note): SupplierCreditNote
    {
        return $this->move($actor, $note, CreditNoteStatus::Approved, 'approved', function (SupplierCreditNote $n) use ($actor): void {
            $actorId = (int) $actor->getAuthIdentifier();
            if ($n->created_by === $actorId || $n->submitted_by === $actorId) {
                throw new BusinessRuleViolation('A credit note must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }
            $n->approved_by = $actorId;
            $n->approved_at = now();
        });
    }

    public function reject(OrganizationMember $actor, SupplierCreditNote $note, string $reason): SupplierCreditNote
    {
        return $this->move($actor, $note, CreditNoteStatus::Rejected, 'rejected', fn (SupplierCreditNote $n) => $n->status_reason = $reason, $reason);
    }

    public function cancel(OrganizationMember $actor, SupplierCreditNote $note, ?string $reason): SupplierCreditNote
    {
        return $this->move($actor, $note, CreditNoteStatus::Cancelled, 'cancelled', fn (SupplierCreditNote $n) => $n->status_reason = $reason, $reason);
    }

    /**
     * Posts the credit to the supplier account (once) and applies it to the linked invoice.
     */
    public function post(OrganizationMember $actor, SupplierCreditNote $note): SupplierCreditNote
    {
        return DB::transaction(function () use ($actor, $note): SupplierCreditNote {
            $note = $this->lock($note);
            if (in_array($note->status, [CreditNoteStatus::Posted, CreditNoteStatus::Reversed], true)) {
                throw new BusinessRuleViolation('This credit note has already been posted.', 'CREDIT_NOTE_ALREADY_POSTED', status: 409);
            }
            $note->status->assertCanTransitionTo(CreditNoteStatus::Posted);
            BusinessDates::assertNotFuture($note->organization_id, $note->credit_date->toDateString(), 'credit_date');

            $invoice = null;
            if ($note->supplier_invoice_id !== null) {
                $invoice = SupplierInvoice::query()->lockForUpdate()->findOrFail($note->supplier_invoice_id);
                $this->settlement->assertPayable($invoice);
                if (BigDecimal::of($note->total)->isGreaterThan($this->settlement->available($invoice))) {
                    throw new BusinessRuleViolation(
                        "The credit exceeds what is left on invoice {$invoice->internal_reference} ({$this->settlement->available($invoice)}).",
                        'CREDIT_EXCEEDS_INVOICE',
                        status: 422,
                    );
                }
            }

            $account = SupplierAccount::query()->where('supplier_id', $note->supplier_id)->firstOrFail();
            $entry = $this->ledger->post(
                $account,
                LedgerEntryType::CreditNote,
                Amounts::parse($note->total, $note->currency_code),
                'supplier_credit_note',
                $note->id,
                $note->credit_date,
                $actor,
                "{$note->number} / {$note->credit_note_number}",
                "Supplier credit note {$note->credit_note_number}",
            );

            if ($invoice !== null) {
                $this->settlement->apply($invoice, BigDecimal::of($note->total));
                $note->applied_amount = $note->total;
            }
            $note->status = CreditNoteStatus::Posted;
            $note->posted_by = (int) $actor->getAuthIdentifier();
            $note->posted_at = now();
            $note->ledger_entry_id = $entry->id;
            $note->save();

            $this->history->record(DocumentKind::SupplierCreditNote, $note, 'posted', CreditNoteStatus::Approved->value, $note->status->value, null, $note->posted_by);
            $this->audit->recordUpdate('supplier_credit_note.posted', 'purchasing', $note, ['ledger_entry' => $entry->ulid, 'invoice' => $invoice?->internal_reference]);

            return $note;
        }, attempts: 3);
    }

    public function reverse(OrganizationMember $actor, SupplierCreditNote $note, string $reason): SupplierCreditNote
    {
        return DB::transaction(function () use ($actor, $note, $reason): SupplierCreditNote {
            $note = $this->lock($note);
            if ($note->status === CreditNoteStatus::Reversed) {
                throw new BusinessRuleViolation('This credit note has already been reversed.', 'ALREADY_REVERSED', status: 409);
            }
            $note->status->assertCanTransitionTo(CreditNoteStatus::Reversed);

            if ($note->supplier_invoice_id !== null && BigDecimal::of($note->applied_amount)->isPositive()) {
                $invoice = SupplierInvoice::query()->lockForUpdate()->findOrFail($note->supplier_invoice_id);
                $this->settlement->apply($invoice, BigDecimal::of($note->applied_amount)->negated());
            }
            $original = SupplierLedgerEntry::query()->findOrFail($note->ledger_entry_id);
            $reversal = $this->ledger->reverse($original, 'supplier_credit_note', $note->id, now(), $actor, "Reversal of {$note->number}: {$reason}");

            $note->status = CreditNoteStatus::Reversed;
            $note->status_reason = $reason;
            $note->reversed_by = (int) $actor->getAuthIdentifier();
            $note->reversed_at = now();
            $note->reversal_ledger_entry_id = $reversal->id;
            $note->applied_amount = '0.0000';
            $note->save();

            $this->history->record(DocumentKind::SupplierCreditNote, $note, 'reversed', CreditNoteStatus::Posted->value, $note->status->value, $reason, $note->reversed_by);
            $this->audit->recordUpdate('supplier_credit_note.reversed', 'purchasing', $note, ['reason' => $reason, 'reversal_entry' => $reversal->ulid]);

            return $note;
        }, attempts: 3);
    }

    // ---------------------------------------------------------------- helpers

    private function move(OrganizationMember $actor, SupplierCreditNote $note, CreditNoteStatus $to, string $action, \Closure $apply, ?string $reason = null): SupplierCreditNote
    {
        return DB::transaction(function () use ($actor, $note, $to, $action, $apply, $reason): SupplierCreditNote {
            $note = $this->lock($note);
            $note->status->assertCanTransitionTo($to);
            if ($to === CreditNoteStatus::PendingApproval && ! $note->lines()->exists()) {
                throw new BusinessRuleViolation('Add at least one line before submitting.', 'CREDIT_NOTE_EMPTY');
            }
            $from = $note->status->value;
            $apply($note);
            $note->status = $to;
            $note->save();

            $this->history->record(DocumentKind::SupplierCreditNote, $note, $action, $from, $to->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('supplier_credit_note.'.$action, 'purchasing', $note, ['reason' => $reason]);

            return $note;
        });
    }

    private function lock(SupplierCreditNote $note): SupplierCreditNote
    {
        return SupplierCreditNote::query()->lockForUpdate()->findOrFail($note->id);
    }

    private function duplicate(string $number): BusinessRuleViolation
    {
        return new BusinessRuleViolation(
            "A supplier credit note numbered {$number} already exists for this supplier.",
            'DUPLICATE_CREDIT_NOTE',
            ['credit_note_number' => ['This credit note number is already recorded.']],
            409,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(SupplierCreditNote $note, array $data): void
    {
        $supplier = Supplier::query()->where('organization_id', $note->organization_id)->where('ulid', (string) $data['supplier_id'])->first();
        $account = $supplier === null ? null : SupplierAccount::query()->where('supplier_id', $supplier->id)->first();
        if ($supplier === null || $account === null) {
            throw ValidationException::withMessages(['supplier_id' => 'The selected supplier has no account.']);
        }

        $invoice = null;
        if (! empty($data['supplier_invoice_id'])) {
            $invoice = SupplierInvoice::query()
                ->where('organization_id', $note->organization_id)->where('supplier_id', $supplier->id)
                ->where('ulid', (string) $data['supplier_invoice_id'])->first();
            if ($invoice === null || ! $invoice->status->isPosted()) {
                throw ValidationException::withMessages(['supplier_invoice_id' => 'Choose a posted invoice of this supplier.']);
            }
        }
        BusinessDates::assertNotFuture($note->organization_id, (string) $data['credit_date'], 'credit_date');

        $note->supplier_id = $supplier->id;
        $note->supplier_invoice_id = $invoice?->id;
        $note->credit_note_number = trim((string) $data['credit_note_number']);
        $note->credit_note_number_normalized = SupplierInvoice::normalizeNumber($note->credit_note_number);
        if ($note->credit_note_number_normalized === '') {
            throw ValidationException::withMessages(['credit_note_number' => 'Enter the supplier credit note number.']);
        }
        $note->reason_type = CreditNoteReason::from((string) $data['reason_type']);
        $note->credit_date = Carbon::parse((string) $data['credit_date']);
        $note->currency_code = $account->currency_code;
        $note->notes = $data['notes'] ?? null;
        $note->status_reason = null;
        $note->subtotal ??= '0.0000';
        $note->total ??= '0.0000';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function replaceLines(SupplierCreditNote $note, array $data): void
    {
        $lines = (array) ($data['lines'] ?? []);
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }
        SupplierCreditNoteLine::query()->where('supplier_credit_note_id', $note->id)->delete();

        $subtotal = $tax = BigDecimal::zero();
        foreach (array_values($lines) as $index => $input) {
            $field = "lines.{$index}";
            $invoiceLineId = null;
            if (! empty($input['supplier_invoice_line_id'])) {
                $invoiceLine = SupplierInvoiceLine::query()->where('ulid', (string) $input['supplier_invoice_line_id'])->where('supplier_invoice_id', $note->supplier_invoice_id)->first();
                if ($invoiceLine === null) {
                    throw ValidationException::withMessages(["{$field}.supplier_invoice_line_id" => 'This line does not belong to the credited invoice.']);
                }
                $invoiceLineId = $invoiceLine->id;
            }
            $quantity = PurchaseAmounts::assertQuantity((string) $input['quantity'], "{$field}.quantity");
            $amounts = PurchaseAmounts::line((string) $quantity, (string) $input['unit_price'], '0', (string) ($input['tax_rate'] ?? '0'), $field);

            $row = new SupplierCreditNoteLine;
            $row->supplier_credit_note_id = $note->id;
            $row->line_no = $index + 1;
            $row->supplier_invoice_line_id = $invoiceLineId;
            $row->description = mb_substr((string) $input['description'], 0, 255);
            $row->quantity = (string) $quantity->toScale(4);
            $row->unit_price = PurchaseAmounts::str(BigDecimal::of((string) $input['unit_price']));
            $row->tax_rate = (string) BigDecimal::of((string) ($input['tax_rate'] ?? '0'))->toScale(4);
            $row->subtotal = $amounts['subtotal'];
            $row->tax_amount = $amounts['tax_amount'];
            $row->total = $amounts['total'];
            $row->save();
            $subtotal = $subtotal->plus($amounts['subtotal']);
            $tax = $tax->plus($amounts['tax_amount']);
        }

        $note->subtotal = PurchaseAmounts::str($subtotal);
        $note->tax_total = PurchaseAmounts::str($tax);
        $note->total = PurchaseAmounts::str($subtotal->plus($tax));
        if (! BigDecimal::of($note->total)->isPositive()) {
            throw ValidationException::withMessages(['lines' => 'The credit note total must be greater than zero.']);
        }
        $note->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SupplierCreditNote $note): array
    {
        return [
            'number' => $note->number,
            'credit_note_number' => $note->credit_note_number,
            'supplier_id' => $note->supplier_id,
            'supplier_invoice_id' => $note->supplier_invoice_id,
            'reason_type' => $note->reason_type->value,
            'currency' => $note->currency_code,
            'total' => $note->total,
        ];
    }
}
