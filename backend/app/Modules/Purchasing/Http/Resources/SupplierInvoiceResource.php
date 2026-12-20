<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Invoices are financial documents: without purchasing.view_prices the
 * amounts are null (the list still shows status and dates).
 *
 * @mixin SupplierInvoice
 */
class SupplierInvoiceResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $c = $this->currency_code;

        return [
            'id' => $this->ulid,
            'internal_reference' => $this->internal_reference,
            'invoice_number' => $this->invoice_number,
            /** @var array{id: string, code: string, name: string} */
            'supplier' => $this->whenLoaded('supplier', fn () => PurchasingJson::supplier($this->supplier)),
            /** The supplier terms version applied to this invoice. */
            'supplier_terms_id' => $this->whenLoaded('supplierTerms', fn () => $this->supplierTerms->ulid),
            /** @var array{id: string, number: string}|null */
            'purchase_order' => $this->whenLoaded('order', fn () => $this->order === null ? null : ['id' => $this->order->ulid, 'number' => $this->order->number]),
            'receipts' => $this->whenLoaded('receipts', fn () => $this->receipts->map(fn ($n) => ['id' => $n->ulid, 'number' => $n->number])->all()),
            'invoice_date' => $this->invoice_date->toDateString(),
            'received_date' => $this->received_date->toDateString(),
            'due_date' => $this->due_date->toDateString(),
            'currency_code' => $c,
            /** @var array{amount: string, currency: string}|null */
            'subtotal' => PurchasingJson::money($request, $this->subtotal, $c),
            /** @var array{amount: string, currency: string}|null */
            'discount_total' => PurchasingJson::money($request, $this->discount_total, $c),
            /** @var array{amount: string, currency: string}|null */
            'tax_total' => PurchasingJson::money($request, $this->tax_total, $c),
            /** @var array{amount: string, currency: string}|null */
            'other_charges' => PurchasingJson::money($request, $this->other_charges, $c),
            /** @var array{amount: string, currency: string}|null */
            'total' => PurchasingJson::money($request, $this->total, $c),
            /** @var array{amount: string, currency: string}|null Paid or credited so far. */
            'amount_settled' => PurchasingJson::money($request, $this->amount_settled, $c),
            /** @var array{amount: string, currency: string}|null */
            'outstanding' => PurchasingJson::money($request, (string) $this->outstanding(), $c),
            'is_overdue' => $this->status->isPayable() && $this->due_date->isPast() && ! $this->due_date->isToday(),
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'match_status' => $this->match_status,
            'match_status_label' => $this->match_status->label(),
            'exception_reason' => $this->exception_reason,
            'matches' => $this->whenLoaded('matches', fn () => $this->matches->map(fn ($m) => [
                'id' => $m->ulid, 'line_id' => $m->supplier_invoice_line_id, 'code' => $m->check_code,
                'message' => $m->message, 'expected' => $m->expected, 'actual' => $m->actual,
            ])->all()),
            /** @var int */
            'line_count' => $this->whenCounted('lines'),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($l) => [
                'id' => $l->ulid,
                'line_no' => $l->line_no,
                'purchase_order_line_id' => $l->orderLine?->ulid,
                'goods_received_note_line_id' => $l->receiptLine?->ulid,
                'product_id' => $l->product?->ulid,
                'description' => $l->description,
                'quantity' => $l->quantity,
                'unit_price' => PurchasingJson::money($request, $l->unit_price, $c),
                'discount_amount' => PurchasingJson::money($request, $l->discount_amount, $c),
                'tax_rate' => PurchasingJson::pricesVisible($request) ? $l->tax_rate : null,
                'subtotal' => PurchasingJson::money($request, $l->subtotal, $c),
                'tax_amount' => PurchasingJson::money($request, $l->tax_amount, $c),
                'total' => PurchasingJson::money($request, $l->total, $c),
            ])->all()),
            'ledger_entry_id' => $this->whenLoaded('ledgerEntry', fn () => $this->ledgerEntry?->ulid),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            /** @var array{id: string, name: string}|null */
            'posted_by' => $this->whenLoaded('poster', fn () => PurchasingJson::user($this->poster)),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
