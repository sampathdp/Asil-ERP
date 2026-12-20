<?php

namespace App\Modules\Sales\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $sales_order_id
 * @property int $line_no
 * @property int $product_id
 * @property string $part_number
 * @property string $description
 * @property string $unit_code
 * @property string $price_type
 * @property string $list_price
 * @property string $unit_price
 * @property string|null $override_reason
 * @property string $quantity_requested
 * @property string $quantity_approved
 * @property string $quantity_reserved
 * @property string $quantity_dispatched
 * @property string $quantity_invoiced
 * @property string $quantity_returned
 * @property string $line_total
 */
class SalesOrderItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tax_snapshot' => 'array'];
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
