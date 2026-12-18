<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Products\Models\Product;
use Brick\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The single lookup for "what does this product cost today". Future sales use
 * current() and copy the result onto the document line; they never re-read a
 * price later.
 */
final class PriceResolver
{
    /**
     * Today's date in the organisation's time zone (business date).
     */
    public function businessDate(int $organizationId): string
    {
        $timezone = (string) Organization::query()->whereKey($organizationId)->value('timezone');

        return Carbon::now($timezone)->toDateString();
    }

    public function current(Product $product, PriceType $type, ?CarbonInterface $date = null): ?Money
    {
        $price = ProductPrice::query()
            ->where('product_id', $product->id)
            ->where('price_type', $type)
            ->where('effective_from', '<=', $date?->toDateString() ?? $this->businessDate($product->organization_id))
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        return $price?->amount;
    }

    /**
     * Current price row per type for several products at once (list screens).
     *
     * @param  list<int>  $productIds
     * @return Collection<int|string, EloquentCollection<string, ProductPrice>> product id => (price type value => row)
     */
    public function currentFor(array $productIds, string $date): Collection
    {
        if ($productIds === []) {
            return collect();
        }

        return ProductPrice::query()
            ->with('creator:id,ulid,name')
            ->whereIn('product_id', $productIds)
            ->where('effective_from', '<=', $date)
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id')
            // Later rows overwrite earlier ones: the last per type is current.
            ->map(fn (EloquentCollection $rows) => $rows->keyBy(fn (ProductPrice $row) => $row->price_type->value));
    }

    /**
     * Prices that take effect after the given date, oldest first.
     *
     * @return Collection<int, ProductPrice>
     */
    public function scheduled(Product $product, string $date): Collection
    {
        return ProductPrice::query()
            ->with('creator:id,ulid,name')
            ->where('product_id', $product->id)
            ->where('effective_from', '>', $date)
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get();
    }
}
