<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesOrder
 */
class SalesOrderResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $prices = (bool) $request->user()?->can(P::ORDERS_VIEW_PRICES);

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            'customer' => ['id' => $this->whenLoaded('customer', fn () => $this->customer->ulid), 'code' => $this->customer_code, 'name' => $this->customer_name],
            'delivery_address' => $this->delivery_address,
            /** @var array{id: string, code: string, name: string}|null */
            'sales_representative' => $this->whenLoaded('representative', fn () => $this->representative === null ? null : ['id' => $this->representative->ulid, 'code' => $this->representative->code, 'name' => $this->representative->name]),
            'sales_channel' => $this->sales_channel,
            'payment_terms' => $this->payment_terms,
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'order_date' => $this->order_date->toDateString(),
            'required_date' => $this->required_date?->toDateString(),
            'customer_reference' => $this->customer_reference,
            'currency_code' => $this->currency_code,
            'subtotal' => $prices ? $this->subtotal : null,
            'tax_total' => $prices ? $this->tax_total : null,
            'total' => $prices ? $this->total : null,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'revision_no' => $this->revision_no,
            /** What the credit check could verify: not_required | limit_only | verified | override. limit_only means outstanding and overdue balances were NOT available. */
            'credit_check' => $this->credit_check,
            'credit_override_reason' => $this->credit_override_reason,
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->part_number, 'description' => $i->description],
                'unit_code' => $i->unit_code,
                'price_type' => $i->price_type,
                'list_price' => $prices ? $i->list_price : null,
                'unit_price' => $prices ? $i->unit_price : null,
                'price_overridden' => $i->override_reason !== null,
                'override_reason' => $prices ? $i->override_reason : null,
                'quantity_requested' => $i->quantity_requested,
                'quantity_approved' => $i->quantity_approved,
                'quantity_reserved' => $i->quantity_reserved,
                'quantity_dispatched' => $i->quantity_dispatched,
                'quantity_invoiced' => $i->quantity_invoiced,
                'quantity_returned' => $i->quantity_returned,
                'line_total' => $prices ? $i->line_total : null,
            ])->all()),
            /** @var int */
            'line_count' => $this->whenCounted('items'),
            'created_by' => $this->whenLoaded('creator', fn () => SalesJson::user($this->creator)),
            'approved_by' => $this->whenLoaded('approver', fn () => SalesJson::user($this->approver)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
