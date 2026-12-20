<?php

namespace App\Modules\Sales\Models;

use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $sales_dispatch_id
 * @property int $line_no
 * @property int $sales_order_item_id
 * @property int $product_id
 * @property int|null $warehouse_location_id
 * @property string $quantity
 * @property int|null $stock_movement_id
 * @property string|null $unit_cost
 * @property string|null $total_cost
 * @property string $quantity_invoiced
 * @property string $quantity_returned
 */
class SalesDispatchItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    /** @return BelongsTo<SalesDispatch, $this> */
    public function dispatch(): BelongsTo
    {
        return $this->belongsTo(SalesDispatch::class, 'sales_dispatch_id');
    }

    /** @return BelongsTo<SalesOrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<WarehouseLocation, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'warehouse_location_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }
}
