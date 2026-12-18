<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Shared\Http\Resources\ApiResource;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;

/**
 * @mixin StockBalance
 */
class StockBalanceResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = InventoryJson::costsVisible($request);
        $pool = $this->pool;
        $average = $pool?->averageUnitCost();
        $currency = $pool->currency_code ?? 'LKR';

        return [
            'id' => $this->ulid,
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => InventoryJson::product($this->product),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => InventoryJson::warehouse($this->warehouse),
            /** @var array{id: string, code: string, name: string}|null */
            'location' => InventoryJson::location($this->location),
            /** Decimal string (4 decimals). */
            'quantity_on_hand' => $this->quantity_on_hand,
            /** Reservations are not used yet (decision B3): equals quantity_on_hand. */
            'available_quantity' => $this->quantity_on_hand,
            /** @var array{amount: string, currency: string}|null Null without inventory.view_costs or without stock. */
            'average_unit_cost' => InventoryJson::money($average, $currency, $costs),
            /** @var array{amount: string, currency: string}|null Quantity x average cost; null without inventory.view_costs. */
            'value' => InventoryJson::money(
                $average === null ? null : BigDecimal::of($this->quantity_on_hand)->multipliedBy(BigDecimal::of($pool->total_value))
                    ->dividedBy(BigDecimal::of($pool->quantity), CostCalculator::SCALE, RoundingMode::HalfUp),
                $currency,
                $costs,
            ),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
