<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportShipmentItem;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Prices and values need import_shipments.view_financials.
 *
 * @mixin ImportShipmentItem
 */
class ShipmentItemResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $financial = (bool) $request->user()?->can(P::SHIPMENTS_VIEW_FINANCIALS);
        /** @var array<string, string>|null $receiving */
        $receiving = $this->resource->getAttribute('receiving');

        return [
            'id' => $this->ulid,
            'line_no' => $this->line_no,
            /** @var array{id: string, part_number: string}|null */
            'product' => $this->whenLoaded('product', fn () => ['id' => $this->product->ulid, 'part_number' => $this->product->part_number]),
            'purchase_order_line_id' => $this->whenLoaded('orderLine', fn () => $this->orderLine->ulid),
            'purchase_order' => $this->whenLoaded('orderLine', fn () => $this->orderLine->relationLoaded('order') ? $this->orderLine->order->number : null),
            'supplier_invoice_id' => $this->whenLoaded('invoice', fn () => $this->invoice?->ulid),
            'part_number' => $this->part_number,
            'description' => $this->description,
            'supplier_product_reference' => $this->supplier_product_reference,
            'unit_code' => $this->unit_code,
            'quantity_ordered' => $this->quantity_ordered,
            'quantity_shipped' => $this->quantity_shipped,
            'quantity_received' => $receiving['received'] ?? null,
            'quantity_rejected' => $receiving['rejected'] ?? null,
            'quantity_damaged' => $receiving['damaged'] ?? null,
            'quantity_outstanding' => $receiving['outstanding'] ?? null,
            'quantity_excess' => $receiving['excess'] ?? null,
            'currency_code' => $this->currency_code,
            'unit_price' => $financial ? $this->unit_price : null,
            'line_value' => $financial ? $this->line_value : null,
            'package_info' => $this->package_info,
            'weight_kg' => $this->weight_kg,
            'volume_cbm' => $this->volume_cbm,
            'notes' => $this->notes,
        ];
    }
}
