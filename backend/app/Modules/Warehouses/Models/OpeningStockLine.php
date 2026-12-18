<?php

namespace App\Modules\Warehouses\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Casts\MoneyCast;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $opening_stock_batch_id
 * @property int $product_id
 * @property int|null $warehouse_location_id
 * @property string $quantity DECIMAL(19,4) as a string
 * @property Money|null $unit_cost
 * @property string $currency_code
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read OpeningStockBatch $batch
 * @property-read Product $product
 * @property-read WarehouseLocation|null $location
 */
class OpeningStockLine extends Model
{
    use HasPublicUlid;

    protected $fillable = ['notes'];

    protected function casts(): array
    {
        return ['unit_cost' => MoneyCast::class.':currency_code'];
    }

    /**
     * @return BelongsTo<OpeningStockBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(OpeningStockBatch::class, 'opening_stock_batch_id');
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
