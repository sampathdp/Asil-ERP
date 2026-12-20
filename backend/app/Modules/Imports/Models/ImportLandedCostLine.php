<?php

namespace App\Modules\Imports\Models;

use App\Modules\Products\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $import_landed_cost_calculation_id
 * @property int $import_shipment_item_id
 * @property int $product_id
 * @property string $quantity
 * @property string $purchase_cost
 * @property string $allocated_freight
 * @property string $allocated_customs
 * @property string $allocated_insurance
 * @property string $allocated_other
 * @property string $allocated_total
 * @property string $excluded_total
 * @property string $total_landed_cost
 * @property string $landed_unit_cost
 * @property string|null $received_quantity
 * @property string|null $pool_quantity_at_posting
 * @property string $posted_value
 * @property string $unabsorbed_value
 * @property-read ImportShipmentItem $item
 * @property-read Product $product
 */
class ImportLandedCostLine extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<ImportShipmentItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ImportShipmentItem::class, 'import_shipment_item_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
