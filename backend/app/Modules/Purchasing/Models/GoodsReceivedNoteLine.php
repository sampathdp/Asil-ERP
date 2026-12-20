<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $goods_received_note_id
 * @property int $line_no
 * @property int $purchase_order_line_id
 * @property int $product_id
 * @property string $unit_code
 * @property int|null $warehouse_location_id
 * @property string $quantity_ordered
 * @property string $quantity_previously_received
 * @property string $quantity_received
 * @property string $quantity_accepted
 * @property string $quantity_rejected
 * @property string $quantity_damaged
 * @property string $quantity_pending_inspection
 * @property string $unit_cost
 * @property string|null $inspection_notes
 * @property string|null $rejection_disposition
 * @property-read GoodsReceivedNote $note
 * @property-read PurchaseOrderLine $orderLine
 * @property-read Product $product
 */
class GoodsReceivedNoteLine extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    /** @return BelongsTo<GoodsReceivedNote, $this> */
    public function note(): BelongsTo
    {
        return $this->belongsTo(GoodsReceivedNote::class, 'goods_received_note_id');
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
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
}
