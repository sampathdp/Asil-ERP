<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Enums\AdjustmentDirection;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $stock_adjustment_id
 * @property int $product_id
 * @property int|null $warehouse_location_id
 * @property AdjustmentDirection $direction
 * @property string $quantity
 * @property string|null $unit_cost
 * @property string $currency_code
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read StockAdjustment $adjustment
 * @property-read Product $product
 * @property-read WarehouseLocation|null $location
 */
class StockAdjustmentLine extends Model
{
    use HasPublicUlid;

    protected $fillable = ['notes'];

    protected function casts(): array
    {
        return ['direction' => AdjustmentDirection::class];
    }

    /**
     * @return BelongsTo<StockAdjustment, $this>
     */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'warehouse_location_id');
    }
}
