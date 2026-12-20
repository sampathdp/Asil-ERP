<?php

namespace App\Modules\CustomerReturns\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $customer_credit_note_id
 * @property int $line_no
 * @property int $customer_return_item_id
 * @property int $sales_invoice_item_id
 * @property int $product_id
 * @property string $part_number
 * @property string $description
 * @property string $unit_code
 * @property string $quantity
 * @property string $unit_price
 * @property string $line_total
 */
class CustomerCreditNoteItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tax_snapshot' => 'array'];
    }

    /** @return BelongsTo<CustomerReturnItem, $this> */
    public function returnItem(): BelongsTo
    {
        return $this->belongsTo(CustomerReturnItem::class, 'customer_return_item_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
