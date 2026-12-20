<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\GoodsReceivedNoteLine;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin GoodsReceivedNoteLine
 */
class GoodsReceiptLineResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'line_no' => $this->line_no,
            'purchase_order_line_id' => $this->whenLoaded('orderLine', fn () => $this->orderLine->ulid),
            'product_id' => $this->whenLoaded('product', fn () => $this->product->ulid),
            'part_number' => $this->whenLoaded('orderLine', fn () => $this->orderLine->part_number),
            'description' => $this->whenLoaded('orderLine', fn () => $this->orderLine->description),
            'unit_code' => $this->unit_code,
            'location' => $this->whenLoaded('location', fn () => $this->location === null ? null : ['id' => $this->location->ulid, 'code' => $this->location->code]),
            'quantity_ordered' => $this->quantity_ordered,
            'quantity_previously_received' => $this->quantity_previously_received,
            'quantity_received' => $this->quantity_received,
            'quantity_accepted' => $this->quantity_accepted,
            'quantity_rejected' => $this->quantity_rejected,
            'quantity_damaged' => $this->quantity_damaged,
            'quantity_pending_inspection' => $this->quantity_pending_inspection,
            /** Purchase cost reference (net of discount, tax excluded); null without purchasing.view_prices. */
            'unit_cost' => PurchasingJson::money($request, $this->unit_cost, $this->note->order->currency_code),
            'inspection_notes' => $this->inspection_notes,
            'rejection_disposition' => $this->rejection_disposition,
        ];
    }
}
