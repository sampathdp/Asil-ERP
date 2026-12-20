<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $purchase_order_id
 * @property int $line_no
 * @property int $product_id
 * @property string $part_number
 * @property string $description
 * @property int $unit_of_measure_id
 * @property string $unit_code
 * @property string $quantity_ordered
 * @property string $unit_price
 * @property string $discount_amount
 * @property string $tax_rate
 * @property string|null $tax_reference
 * @property string $subtotal
 * @property string $tax_amount
 * @property string $total
 * @property string $quantity_received accepted quantity posted to stock
 * @property string $quantity_rejected rejected + damaged quantity (never stock)
 * @property string $quantity_invoiced
 * @property int $revision_no_added
 * @property string|null $notes
 * @property-read PurchaseOrder $order
 * @property-read Product $product
 */
class PurchaseOrderLine extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Ordered minus accepted quantity: rejected and damaged goods do not fulfil the order. */
    public function outstanding(): BigDecimal
    {
        $outstanding = BigDecimal::of($this->quantity_ordered)->minus($this->quantity_received);

        return $outstanding->isNegative() ? BigDecimal::zero() : $outstanding;
    }
}
