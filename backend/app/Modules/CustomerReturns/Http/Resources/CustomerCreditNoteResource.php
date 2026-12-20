<?php

namespace App\Modules\CustomerReturns\Http\Resources;

use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\Sales\Http\Resources\SalesJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin CustomerCreditNote
 */
class CustomerCreditNoteResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'number' => $this->number,
            'customer' => ['code' => $this->customer_code, 'name' => $this->customer_name],
            /** @var array{id: string, number: string}|null */
            'customer_return' => $this->whenLoaded('customerReturn', fn () => ['id' => $this->customerReturn->ulid, 'number' => $this->customerReturn->number]),
            /** @var array{id: string, number: string}|null */
            'invoice' => $this->whenLoaded('invoice', fn () => ['id' => $this->invoice->ulid, 'number' => $this->invoice->number]),
            'credit_date' => $this->credit_date->toDateString(),
            'currency_code' => $this->currency_code,
            'subtotal' => $this->subtotal,
            'tax_total' => $this->tax_total,
            'total' => $this->total,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** pending_ar_integration until Stage 2.8 (Accounts Receivable) binds the receivables contract. Nothing is refunded or settled here. */
            'financial_posting_status' => $this->financial_posting_status,
            'issued_at' => $this->issued_at?->toIso8601String(),
            'issued_by' => $this->whenLoaded('issuer', fn () => SalesJson::user($this->issuer)),
            'created_by' => $this->whenLoaded('creator', fn () => SalesJson::user($this->creator)),
            'line_count' => $this->whenCounted('items'),
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'return_line_id' => $i->relationLoaded('returnItem') ? $i->returnItem->ulid : null,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->part_number, 'description' => $i->description],
                'unit_code' => $i->unit_code,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'line_total' => $i->line_total,
            ])->all()),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
