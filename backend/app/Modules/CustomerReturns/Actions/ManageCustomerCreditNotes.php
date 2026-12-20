<?php

namespace App\Modules\CustomerReturns\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\CustomerReturns\Enums\CreditNoteStatus;
use App\Modules\CustomerReturns\Enums\CustomerReturnStatus;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\CustomerReturns\Models\CustomerCreditNoteItem;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\CustomerReturns\Models\CustomerReturnItem;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesLinePricer;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer credit notes (operational). A note credits quantity ACCEPTED on a completed return at the
 * invoice's own unit price. Creating a note holds the credited quantity on the return line, so the
 * same units can never be credited twice; cancelling releases it.
 *
 * Financial boundary (ADR-055): no refund, settlement, payment, ledger or receivable is written. The
 * note stays financial_posting_status 'pending_ar_integration' until Stage 2.8 binds the receivables
 * contract. Tax is not calculated (no tax rules exist); the invoice line's tax snapshot is copied.
 *
 * Lock order: order -> return -> return items (ascending id) -> note.
 */
final class ManageCustomerCreditNotes
{
    private const SCALE = 4;

    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  credit_date, notes, lines[{return_line_id, quantity}]
     */
    public function create(OrganizationMember $actor, CustomerReturn $return, array $data): CustomerCreditNote
    {
        $this->numbers->ensureSeries($return->organization_id, DocumentType::CustomerCreditNote);

        return DB::transaction(function () use ($actor, $return, $data): CustomerCreditNote {
            SalesOrder::query()->lockForUpdate()->findOrFail($return->sales_order_id);
            $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            if ($return->status !== CustomerReturnStatus::Completed) {
                throw new BusinessRuleViolation('A credit note can only be raised once the returned goods have been posted to stock.', 'RETURN_NOT_COMPLETED', status: 409);
            }
            $date = (string) $data['credit_date'];
            BusinessDates::assertNotFuture($return->organization_id, $date, 'credit_date');

            $lines = (array) $data['lines'];
            $items = CustomerReturnItem::query()->where('customer_return_id', $return->id)->orderBy('id')->lockForUpdate()->get()->keyBy('ulid');

            $note = new CustomerCreditNote;
            $note->organization_id = $return->organization_id;
            $note->branch_id = $return->branch_id;
            $note->number = $this->numbers->next($return->organization_id, DocumentType::CustomerCreditNote);
            $note->customer_return_id = $return->id;
            $note->sales_invoice_id = $return->sales_invoice_id;
            $note->customer_id = $return->customer_id;
            $note->sales_representative_id = $return->sales_representative_id;
            $note->customer_code = $return->customer_code;
            $note->customer_name = $return->customer_name;
            $note->credit_date = Carbon::parse($date);
            $note->currency_code = $return->currency_code;
            $note->notes = $data['notes'] ?? null;
            $note->status = CreditNoteStatus::Draft;
            $note->financial_posting_status = 'pending_ar_integration';
            $note->created_by = (int) $actor->getAuthIdentifier();
            $note->save();

            $subtotal = BigDecimal::zero();
            $taken = [];
            foreach ($lines as $index => $line) {
                $field = "lines.{$index}";
                /** @var CustomerReturnItem|null $item */
                $item = $items->get((string) $line['return_line_id']);
                if ($item === null) {
                    throw new BusinessRuleViolation('The line does not belong to this return.', 'LINE_NOT_ON_RETURN', ["{$field}.return_line_id" => ['Unknown return line.']]);
                }
                $quantity = BigDecimal::of((string) $line['quantity']);
                if (! $quantity->isPositive()) {
                    throw new BusinessRuleViolation('The quantity must be greater than zero.', 'QUANTITY_INVALID', ["{$field}.quantity" => ['Enter a quantity above zero.']]);
                }
                $taken[$item->id] = ($taken[$item->id] ?? BigDecimal::zero())->plus($quantity);
                $accepted = BigDecimal::of($item->quantity_received)->minus($item->quantity_rejected);
                $left = $accepted->minus($item->quantity_credited);
                if ($taken[$item->id]->isGreaterThan($left)) {
                    throw new BusinessRuleViolation("Only {$left->toScale(self::SCALE)} of {$item->part_number} is left to credit.", 'OVER_CREDIT', ["{$field}.quantity" => ["Only {$left->toScale(self::SCALE)} left to credit."]], 409);
                }
                $item->quantity_credited = (string) BigDecimal::of($item->quantity_credited)->plus($quantity)->toScale(self::SCALE);
                $item->save();

                $total = SalesLinePricer::lineTotal($quantity, $item->unit_price);
                $row = new CustomerCreditNoteItem([
                    'line_no' => $index + 1,
                    'part_number' => $item->part_number,
                    'description' => $item->description,
                    'unit_code' => $item->unit_code,
                    'quantity' => (string) $quantity->toScale(self::SCALE),
                    'unit_price' => $item->unit_price,
                    'line_total' => (string) $total,
                ]);
                $row->customer_credit_note_id = $note->id;
                $row->customer_return_item_id = $item->id;
                $row->sales_invoice_item_id = $item->sales_invoice_item_id;
                $row->product_id = $item->product_id;
                $row->save();
                $subtotal = $subtotal->plus($total);
            }
            $note->subtotal = (string) $subtotal->toScale(self::SCALE);
            $note->tax_total = '0.0000'; // no tax rules are configured or invented
            $note->total = (string) $subtotal->toScale(self::SCALE);
            $note->save();

            $this->history->record(SalesDocumentKind::CreditNote, $note, 'created', null, $note->status->value, null, $note->created_by);
            $this->audit->record('customer_credit_note.created', 'customer_returns', $note, [], ['number' => $note->number, 'return' => $return->number, 'total' => $note->total]);

            return $note;
        }, attempts: 3);
    }

    public function issue(OrganizationMember $actor, CustomerCreditNote $note): CustomerCreditNote
    {
        return DB::transaction(function () use ($actor, $note): CustomerCreditNote {
            $note = CustomerCreditNote::query()->lockForUpdate()->findOrFail($note->id);
            $note->status->assertCanTransitionTo(CreditNoteStatus::Issued);
            $note->status = CreditNoteStatus::Issued;
            $note->issued_by = (int) $actor->getAuthIdentifier();
            $note->issued_at = now();
            $note->save();
            $this->history->record(SalesDocumentKind::CreditNote, $note, 'issued', CreditNoteStatus::Draft->value, $note->status->value, null, $note->issued_by);
            $this->audit->recordUpdate('customer_credit_note.issued', 'customer_returns', $note);

            return $note;
        });
    }

    /** Cancel and release the credited quantity. Refused once Stage 2.8 has posted the note to receivables. */
    public function cancel(OrganizationMember $actor, CustomerCreditNote $note, string $reason): CustomerCreditNote
    {
        return DB::transaction(function () use ($actor, $note, $reason): CustomerCreditNote {
            $header = CustomerCreditNote::query()->findOrFail($note->id);
            $return = CustomerReturn::query()->findOrFail($header->customer_return_id);
            SalesOrder::query()->lockForUpdate()->findOrFail($return->sales_order_id);
            CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
            $note = CustomerCreditNote::query()->lockForUpdate()->findOrFail($note->id);
            $note->status->assertCanTransitionTo(CreditNoteStatus::Cancelled);
            if ($note->financial_posting_status !== 'pending_ar_integration') {
                throw new BusinessRuleViolation('This credit note has been posted to receivables and can only be reversed there.', 'CREDIT_NOTE_POSTED', status: 409);
            }
            $lines = CustomerCreditNoteItem::query()->where('customer_credit_note_id', $note->id)->orderBy('customer_return_item_id')->get();
            $items = CustomerReturnItem::query()->whereIn('id', $lines->pluck('customer_return_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($lines as $line) {
                $item = $items->get($line->customer_return_item_id);
                $item->quantity_credited = (string) BigDecimal::of($item->quantity_credited)->minus($line->quantity)->toScale(self::SCALE);
                $item->save();
            }

            $from = $note->status->value;
            $note->status = CreditNoteStatus::Cancelled;
            $note->status_reason = $reason;
            $note->cancelled_by = (int) $actor->getAuthIdentifier();
            $note->cancelled_at = now();
            $note->save();
            $this->history->record(SalesDocumentKind::CreditNote, $note, 'cancelled', $from, $note->status->value, $reason, $note->cancelled_by);
            $this->audit->recordUpdate('customer_credit_note.cancelled', 'customer_returns', $note, ['reason' => $reason]);

            return $note;
        });
    }
}
