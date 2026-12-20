<?php

namespace App\Modules\Sales\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $sales_invoice_id
 * @property int $line_no
 * @property int $sales_dispatch_item_id
 * @property int $sales_order_item_id
 * @property int $product_id
 * @property string $part_number
 * @property string $description
 * @property string $unit_code
 * @property string $quantity
 * @property string $list_price
 * @property string $unit_price
 * @property string $line_total
 * @property string $quantity_returned
 */
class SalesInvoiceItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tax_snapshot' => 'array'];
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return BelongsTo<SalesDispatchItem, $this> */
    public function dispatchItem(): BelongsTo
    {
        return $this->belongsTo(SalesDispatchItem::class, 'sales_dispatch_item_id');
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
}
