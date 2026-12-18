<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Http\Resources\ApiResource;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;

/**
 * One product row of the current stock and valuation reports.
 *
 * @mixin Product
 */
class ProductStockReportResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = InventoryJson::costsVisible($request);
        /** @var ProductCostPool|null $pool */
        $pool = $this->resource->relationLoaded('costPool') ? $this->resource->getRelation('costPool') : null;
        $currency = $pool->currency_code ?? 'LKR';

        $attributes = $this->resource->getAttributes();
        $onHand = $attributes['on_hand'] ?? null;
        $inTransit = $attributes['in_transit'] ?? null;
        $total = $attributes['total_quantity']
            ?? BigDecimal::of((string) ($onHand ?? '0'))->plus((string) ($inTransit ?? '0'));
        $total = BigDecimal::of((string) $total);

        $average = $pool?->averageUnitCost();
        $value = $pool === null || ! BigDecimal::of($pool->quantity)->isPositive() ? null
            : $total->multipliedBy($pool->total_value)->dividedBy($pool->quantity, CostCalculator::SCALE, RoundingMode::HalfUp);

        return [
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => InventoryJson::product($this->resource),
            /** On hand in the user's warehouses (null for a past-date valuation). */
            'on_hand' => $onHand === null ? null : (string) BigDecimal::of((string) $onHand)->toScale(4),
            /** Dispatched, not yet received (null for a past-date valuation). */
            'in_transit' => $inTransit === null ? null : (string) BigDecimal::of((string) $inTransit)->toScale(4),
            'total_quantity' => (string) $total->toScale(4),
            /** @var array{amount: string, currency: string}|null */
            'average_unit_cost' => InventoryJson::money($average, $currency, $costs),
            /** @var array{amount: string, currency: string}|null Total quantity x average cost. */
            'value' => InventoryJson::money($value, $currency, $costs),
        ];
    }
}
