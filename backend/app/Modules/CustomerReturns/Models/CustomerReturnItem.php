<?php

namespace App\Modules\CustomerReturns\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $ulid
 * @property int $customer_return_id
 * @property int $line_no
 * @property int $sales_invoice_item_id
 * @property int $sales_dispatch_item_id
 * @property int $sales_order_item_id
 * @property int $product_id
 * @property int $reason_id
 * @property string $part_number
 * @property string $description
 * @property string $unit_code
 * @property string $quantity_requested
 * @property string $quantity_received
 * @property string $quantity_rejected
 * @property string $quantity_credited
 * @property string $unit_price
 * @property string|null $unit_cost
 * @property string|null $condition_notes
 * @property string|null $inspection_notes
 * @property bool $warranty_claim
 * @property string|null $supplier_return_reference
 */
class CustomerReturnItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['warranty_claim' => 'boolean'];
    }

    /** @return BelongsTo<CustomerReturn, $this> */
    public function customerReturn(): BelongsTo
    {
        return $this->belongsTo(CustomerReturn::class);
    }

    /** @return BelongsTo<SalesInvoiceItem, $this> */
    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(SalesInvoiceItem::class, 'sales_invoice_item_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<CustomerReturnReason, $this> */
    public function reason(): BelongsTo
    {
        return $this->belongsTo(CustomerReturnReason::class, 'reason_id');
    }

    /** @return HasMany<CustomerReturnDisposition, $this> */
    public function dispositions(): HasMany
    {
        return $this->hasMany(CustomerReturnDisposition::class)->orderBy('id');
    }
}
