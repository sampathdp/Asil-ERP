<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;

/**
 * One warehouse x product row of the warehouse stock report.
 *
 * @property array{warehouse: Warehouse, product: Product, quantity_on_hand: string, pool: ProductCostPool|null} $resource
 */
class WarehouseStockReportResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = InventoryJson::costsVisible($request);
        $pool = $this->resource['pool'];
        $quantity = BigDecimal::of($this->resource['quantity_on_hand']);
        $currency = $pool->currency_code ?? 'LKR';
        $value = $pool === null || ! BigDecimal::of($pool->quantity)->isPositive() ? null
            : $quantity->multipliedBy($pool->total_value)->dividedBy($pool->quantity, CostCalculator::SCALE, RoundingMode::HalfUp);

        return [
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => InventoryJson::warehouse($this->resource['warehouse']),
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => InventoryJson::product($this->resource['product']),
            'quantity_on_hand' => (string) $quantity->toScale(4),
            /** @var array{amount: string, currency: string}|null */
            'average_unit_cost' => InventoryJson::money($pool?->averageUnitCost(), $currency, $costs),
            /** @var array{amount: string, currency: string}|null */
            'value' => InventoryJson::money($value, $currency, $costs),
        ];
    }
}
