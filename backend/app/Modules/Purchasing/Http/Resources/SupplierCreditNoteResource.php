<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SupplierCreditNote
 */
class SupplierCreditNoteResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $c = $this->currency_code;

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            'credit_note_number' => $this->credit_note_number,
            /** @var array{id: string, code: string, name: string} */
            'supplier' => $this->whenLoaded('supplier', fn () => PurchasingJson::supplier($this->supplier)),
            /** @var array{id: string, internal_reference: string, invoice_number: string}|null */
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice === null ? null : ['id' => $this->invoice->ulid, 'internal_reference' => $this->invoice->internal_reference, 'invoice_number' => $this->invoice->invoice_number]),
            'reason_type' => $this->reason_type,
            'reason_label' => $this->reason_type->label(),
            'credit_date' => $this->credit_date->toDateString(),
            'currency_code' => $c,
            /** @var array{amount: string, currency: string}|null */
            'subtotal' => PurchasingJson::money($request, $this->subtotal, $c),
            /** @var array{amount: string, currency: string}|null */
            'tax_total' => PurchasingJson::money($request, $this->tax_total, $c),
            /** @var array{amount: string, currency: string}|null */
            'total' => PurchasingJson::money($request, $this->total, $c),
            /** @var array{amount: string, currency: string}|null Applied to the linked invoice. */
            'applied_amount' => PurchasingJson::money($request, $this->applied_amount, $c),
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($l) => [
                'id' => $l->ulid, 'line_no' => $l->line_no, 'description' => $l->description, 'quantity' => $l->quantity,
                'unit_price' => PurchasingJson::money($request, $l->unit_price, $c),
                'tax_rate' => PurchasingJson::pricesVisible($request) ? $l->tax_rate : null,
                'subtotal' => PurchasingJson::money($request, $l->subtotal, $c),
                'tax_amount' => PurchasingJson::money($request, $l->tax_amount, $c),
                'total' => PurchasingJson::money($request, $l->total, $c),
            ])->all()),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
