<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockAdjustmentLine;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin StockAdjustmentLine
 */
class StockAdjustmentLineResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => $this->whenLoaded('product', fn () => InventoryJson::product($this->product)),
            /** @var array{id: string, code: string, name: string}|null */
            'location' => $this->whenLoaded('location', fn () => InventoryJson::location($this->location)),
            'direction' => $this->direction,
            /** Decimal string (4 decimals). */
            'quantity' => $this->quantity,
            /**
             * Used only for an increase when the product has no stock anywhere at
             * posting time; otherwise increases are valued at the average cost.
             *
             * @var array{amount: string, currency: string}|null
             */
            'unit_cost' => InventoryJson::money($this->unit_cost, $this->currency_code, InventoryJson::costsVisible($request)),
            'notes' => $this->notes,
        ];
    }
}
