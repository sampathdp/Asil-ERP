<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin StockMovement
 */
class StockMovementResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = InventoryJson::costsVisible($request);

        return [
            'id' => $this->ulid,
            /** @var string */
            'posting_id' => $this->whenLoaded('posting', fn () => $this->posting->ulid),
            'movement_type' => $this->movement_type,
            'movement_type_label' => $this->movement_type->label(),
            /** "in" or "out" */
            'direction' => $this->movement_type->isInbound() ? 'in' : 'out',
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => $this->whenLoaded('product', fn () => InventoryJson::product($this->product)),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => InventoryJson::warehouse($this->warehouse)),
            /** @var array{id: string, code: string, name: string}|null */
            'location' => $this->whenLoaded('location', fn () => InventoryJson::location($this->location)),
            /** @var array{id: string, code: string, name: string} */
            'branch' => $this->whenLoaded('branch', fn () => ['id' => $this->branch->ulid, 'code' => $this->branch->code, 'name' => $this->branch->name]),
            /** Decimal string (4 decimals). */
            'quantity_in' => $this->quantity_in,
            /** Decimal string (4 decimals). */
            'quantity_out' => $this->quantity_out,
            /** Quantity at this warehouse/location after the movement; null for a transfer shortage. */
            'balance_quantity_after' => $this->balance_quantity_after,
            /** @var array{amount: string, currency: string}|null Null without inventory.view_costs. */
            'unit_cost' => InventoryJson::money($this->unit_cost, $this->currency_code, $costs),
            /** @var array{amount: string, currency: string}|null Null without inventory.view_costs. */
            'total_value' => InventoryJson::money($this->total_value, $this->currency_code, $costs),
            'reference_number' => $this->reference_number,
            /** YYYY-MM-DD */
            'transaction_date' => $this->transaction_date->toDateString(),
            'posted_at' => $this->posted_at->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'posted_by' => $this->whenLoaded('poster', fn () => InventoryJson::user($this->poster)),
            /** Public id of the movement this one reverses. */
            'reverses_movement_id' => $this->whenLoaded('reverses', fn () => $this->reverses?->ulid),
        ];
    }
}
