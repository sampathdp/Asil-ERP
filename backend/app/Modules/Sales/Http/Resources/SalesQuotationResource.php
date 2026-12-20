<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesQuotation
 */
class SalesQuotationResource extends ApiResource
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
            'quotation_date' => $this->quotation_date->toDateString(),
            'valid_until' => $this->valid_until->toDateString(),
            'currency_code' => $this->currency_code,
            'subtotal' => $prices ? $this->subtotal : null,
            'tax_total' => $prices ? $this->tax_total : null,
            'total' => $prices ? $this->total : null,
            'notes' => $this->notes,
            'terms' => $this->terms,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'revision_no' => $this->revision_no,
            /** @var array{id: string, number: string}|null */
            'sales_order' => $this->whenLoaded('order', fn () => $this->order === null ? null : ['id' => $this->order->ulid, 'number' => $this->order->number]),
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->part_number, 'description' => $i->description],
                'unit_code' => $i->unit_code,
                'price_type' => $i->price_type,
                'list_price' => $prices ? $i->list_price : null,
                'unit_price' => $prices ? $i->unit_price : null,
                'price_overridden' => $i->override_reason !== null,
                'quantity' => $i->quantity_requested,
                'line_total' => $prices ? $i->line_total : null,
            ])->all()),
            /** @var int */
            'line_count' => $this->whenCounted('items'),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
