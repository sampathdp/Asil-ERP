<?php

namespace App\Modules\Sales\Models;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $sales_quotation_id
 * @property int $line_no
 * @property int $product_id
 * @property int $unit_of_measure_id
 * @property string $part_number
 * @property string $description
 * @property string $unit_code
 * @property string $price_type
 * @property string $list_price
 * @property string $unit_price
 * @property string|null $override_reason
 * @property int|null $override_by
 * @property string $quantity_requested
 * @property string $line_total
 */
class SalesQuotationItem extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tax_snapshot' => 'array'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
