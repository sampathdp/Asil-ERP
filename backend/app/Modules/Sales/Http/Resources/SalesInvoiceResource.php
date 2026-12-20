<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesInvoice
 */
class SalesInvoiceResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, number: string}|null */
            'order' => $this->whenLoaded('order', fn () => ['id' => $this->order->ulid, 'number' => $this->order->number, 'customer_reference' => $this->order->customer_reference]),
            'customer' => ['code' => $this->customer_code, 'name' => $this->customer_name, 'billing_address' => $this->billing_address],
            'payment_terms' => $this->payment_terms,
            'credit_period_days' => $this->credit_period_days,
            'invoice_date' => $this->invoice_date->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'currency_code' => $this->currency_code,
            'subtotal' => $this->subtotal,
            'tax_total' => $this->tax_total,
            'total' => $this->total,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** pending_ar_integration until Stage 2.8: no receivable, ledger entry or payment exists for this invoice. */
            'financial_posting_status' => $this->financial_posting_status,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'issued_by' => $this->whenLoaded('issuer', fn () => SalesJson::user($this->issuer)),
            'created_by' => $this->whenLoaded('creator', fn () => SalesJson::user($this->creator)),
            /** @var int */
            'line_count' => $this->whenCounted('items'),
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'dispatch_line_id' => $i->relationLoaded('dispatchItem') ? $i->dispatchItem->ulid : null,
                'dispatch_number' => $i->relationLoaded('dispatchItem') && $i->dispatchItem->relationLoaded('dispatch') ? $i->dispatchItem->dispatch->number : null,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->part_number, 'description' => $i->description],
                'unit_code' => $i->unit_code,
                'quantity' => $i->quantity,
                'list_price' => $i->list_price,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
                'quantity_returned' => $i->quantity_returned,
            ])->all()),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
