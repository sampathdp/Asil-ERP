<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Products\Models\Product;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Organisation-wide weighted-average cost pool of one product (decision B1):
 * quantity on hand in all warehouses plus in transit, and its total value.
 * The average is derived (value / quantity), never stored rounded.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $product_id
 * @property string $quantity
 * @property string $total_value
 * @property string $currency_code
 * @property int|null $last_movement_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Product $product
 */
class ProductCostPool extends Model
{
    protected $guarded = [];

    public function averageUnitCost(): ?BigDecimal
    {
        return CostCalculator::average(BigDecimal::of($this->quantity), BigDecimal::of($this->total_value));
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
