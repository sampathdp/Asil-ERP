<?php

namespace App\Modules\Sales\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $sales_pick_id
 * @property int $line_no
 * @property int $sales_order_item_id
 * @property int $product_id
 * @property string $part_number
 * @property string $description
 * @property string $unit_code
 * @property int|null $warehouse_location_id
 * @property string $quantity_requested
 * @property string $quantity_reserved
 * @property string $quantity_to_pick
 * @property string $quantity_picked
 * @property string $quantity_short
 * @property string|null $notes
 */
class SalesPickItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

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

    /** @return BelongsTo<SalesOrderItem, $this> */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class, 'sales_order_item_id');
    }
}
