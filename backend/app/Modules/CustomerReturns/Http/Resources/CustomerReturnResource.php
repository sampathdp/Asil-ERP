<?php

namespace App\Modules\CustomerReturns\Http\Resources;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\Sales\Http\Resources\SalesJson;
use App\Modules\Sales\SalesPermissions as SP;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin CustomerReturn
 */
class CustomerReturnResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $prices = (bool) $request->user()?->can(SP::ORDERS_VIEW_PRICES);
        $costs = (bool) $request->user()?->can(P::VIEW_COSTS);

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            'customer' => ['code' => $this->customer_code, 'name' => $this->customer_name],
            /** @var array{id: string, number: string}|null */
            'invoice' => $this->whenLoaded('invoice', fn () => ['id' => $this->invoice->ulid, 'number' => $this->invoice->number]),
            /** @var array{id: string, number: string}|null */
            'order' => $this->whenLoaded('order', fn () => ['id' => $this->order->ulid, 'number' => $this->order->number]),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'return_date' => $this->return_date->toDateString(),
            'currency_code' => $this->currency_code,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'created_by' => $this->whenLoaded('creator', fn () => SalesJson::user($this->creator)),
            'approved_by' => $this->whenLoaded('approver', fn () => SalesJson::user($this->approver)),
            'inspected_by' => $this->whenLoaded('inspector', fn () => SalesJson::user($this->inspector)),
            'received_at' => $this->received_at?->toIso8601String(),
            'inspected_at' => $this->inspected_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            /** Stock posting made when the return was posted to stock. */
            'stock_posting' => $this->stock_posting_id,
            /** Draft stock adjustment raised for scrapped goods, awaiting its own approval. */
            'stock_adjustment_id' => $this->whenLoaded('adjustment', fn () => $this->adjustment?->ulid),
            'line_count' => $this->whenCounted('items'),
            'lines' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->ulid,
                'line_no' => $i->line_no,
                'invoice_line_id' => $i->relationLoaded('invoiceItem') ? $i->invoiceItem->ulid : null,
                'product' => ['id' => $i->relationLoaded('product') ? $i->product->ulid : null, 'part_number' => $i->part_number, 'description' => $i->description],
                'unit_code' => $i->unit_code,
                'reason' => $i->relationLoaded('reason') ? ['id' => $i->reason->ulid, 'code' => $i->reason->code, 'name' => $i->reason->name] : null,
                'quantity_requested' => $i->quantity_requested,
                'quantity_received' => $i->quantity_received,
                'quantity_rejected' => $i->quantity_rejected,
                'quantity_credited' => $i->quantity_credited,
                'unit_price' => $prices ? $i->unit_price : null,
                'unit_cost' => $costs ? $i->unit_cost : null,
                'condition_notes' => $i->condition_notes,
                'inspection_notes' => $i->inspection_notes,
                'warranty_claim' => $i->warranty_claim,
                'supplier_return_reference' => $i->supplier_return_reference,
                'dispositions' => $i->relationLoaded('dispositions') ? $i->dispositions->map(fn ($d) => [
                    'id' => $d->ulid,
                    'disposition' => $d->disposition,
                    'quantity' => $d->quantity,
                    'location' => $d->relationLoaded('location') && $d->location !== null ? ['id' => $d->location->ulid, 'code' => $d->location->code, 'name' => $d->location->name] : null,
                    'total_value' => $costs ? $d->total_value : null,
                    'posted' => $d->stock_movement_id !== null,
                ])->all() : [],
            ])->all()),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
