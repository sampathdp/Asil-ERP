<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Quantity on hand of one product at one warehouse location (or unlocated in
 * the warehouse). Written only by StockLedger, in the posting transaction.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $warehouse_id
 * @property int|null $warehouse_location_id
 * @property int $location_key
 * @property int $product_id
 * @property string $quantity_on_hand
 * @property int|null $last_movement_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Product $product
 * @property-read Warehouse $warehouse
 * @property-read WarehouseLocation|null $location
 * @property-read ProductCostPool|null $pool
 */
class StockBalance extends Model
{
    use HasPublicUlid;

    protected $guarded = ['location_key'];

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'warehouse_location_id');
    }

    /**
     * @return BelongsTo<ProductCostPool, $this>
     */
    public function pool(): BelongsTo
    {
        return $this->belongsTo(ProductCostPool::class, 'product_id', 'product_id');
    }
}
