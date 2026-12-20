<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Inventory\InventoryPermissions;
use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesDispatch
 */
class SalesDispatchResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = (bool) $request->user()?->can(InventoryPermissions::VIEW_COSTS);

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, number: string, status: string}|null */
            'order' => $this->whenLoaded('order', fn () => ['id' => $this->order->ulid, 'number' => $this->order->number, 'status' => $this->order->status->value, 'customer_code' => $this->order->customer_code, 'customer_name' => $this->order->customer_name]),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'dispatch_date' => $this->dispatch_date->toDateString(),
            'transport_method' => $this->transport_method,
            'vehicle_number' => $this->vehicle_number,
            'driver_name' => $this->driver_name,
            'delivery_address' => $this->delivery_address,
            'delivery_reference' => $this->delivery_reference,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** @var array{id: string, reference_number: string}|null */
            'posting' => $this->whenLoaded('posting', fn () => $this->posting === null ? null : ['id' => $this->posting->ulid, 'reference_number' => $this->posting->reference_number]),
            'posted_at' => $this->posted_at?->toIso8601String(),
            'posted_by' => $this->whenLoaded('poster', fn () => SalesJson::user($this->poster)),
            'created_by' => $this->whenLoaded('creator', fn () => SalesJson::user($this->creator)),
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'order_line_id' => $i->relationLoaded('orderItem') ? $i->orderItem->ulid : null,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->relationLoaded('orderItem') ? $i->orderItem->part_number : null, 'description' => $i->relationLoaded('orderItem') ? $i->orderItem->description : null],
                'unit_code' => $i->relationLoaded('orderItem') ? $i->orderItem->unit_code : null,
                'location' => $i->relationLoaded('location') && $i->location !== null ? ['id' => $i->location->ulid, 'code' => $i->location->code] : null,
                'quantity' => $i->quantity,
                'quantity_invoiced' => $i->quantity_invoiced,
                'quantity_returned' => $i->quantity_returned,
                'unit_cost' => $costs ? $i->unit_cost : null,
                'total_cost' => $costs ? $i->total_cost : null,
            ])->all()),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
