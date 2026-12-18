<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Casts\MoneyCast;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One version of one price of a product. Append-only.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $product_id
 * @property PriceType $price_type
 * @property Money $amount
 * @property string $currency_code
 * @property Carbon $effective_from
 * @property string|null $reason
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read Product $product
 * @property-read Model|null $creator
 */
class ProductPrice extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'price_type' => PriceType::class,
            'amount' => MoneyCast::class.':currency_code',
            'effective_from' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Product prices are append-only; add a new price instead.'));
        static::deleting(fn () => throw new LogicException('Product prices are append-only; add a new price instead.'));
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'created_by');
    }
}
