<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Sales\Models\SalesPick;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesPick
 */
class SalesPickResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, number: string, status: string, customer_name: string}|null */
            'order' => $this->whenLoaded('order', fn () => ['id' => $this->order->ulid, 'number' => $this->order->number, 'status' => $this->order->status->value, 'customer_name' => $this->order->customer_name]),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'notes' => $this->notes,
            'picked_by' => $this->whenLoaded('picker', fn () => SalesJson::user($this->picker)),
            'picked_at' => $this->picked_at?->toIso8601String(),
            'created_by' => $this->whenLoaded('creator', fn () => SalesJson::user($this->creator)),
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'order_line_id' => $i->relationLoaded('orderItem') ? $i->orderItem->ulid : null,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->part_number, 'description' => $i->description],
                'unit_code' => $i->unit_code,
                /** Bin / rack / shelf holding the most stock when the list was made. */
                'location' => $i->relationLoaded('location') && $i->location !== null ? ['id' => $i->location->ulid, 'code' => $i->location->code, 'name' => $i->location->name] : null,
                'quantity_requested' => $i->quantity_requested,
                'quantity_reserved' => $i->quantity_reserved,
                'quantity_to_pick' => $i->quantity_to_pick,
                'quantity_picked' => $i->quantity_picked,
                'quantity_short' => $i->quantity_short,
                'notes' => $i->notes,
            ])->all()),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
