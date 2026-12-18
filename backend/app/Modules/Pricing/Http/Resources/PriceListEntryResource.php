<?php

namespace App\Modules\Pricing\Http\Resources;

use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A product with its current prices. The controller attaches the prices as
 * the "currentPrices" relation (price type value => ProductPrice).
 *
 * @mixin Product
 */
class PriceListEntryResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Collection<string, ProductPrice> $current */
        $current = $this->resource->relationLoaded('currentPrices') ? $this->resource->getRelation('currentPrices') : collect();
        $price = fn (PriceType $type): ?array => isset($current[$type->value]) ? [
            ...Amounts::toJson($current[$type->value]->amount),
            'effective_from' => $current[$type->value]->effective_from->toDateString(),
        ] : null;

        return [
            'id' => $this->ulid,
            'part_number' => $this->part_number,
            'description' => $this->description,
            'is_active' => $this->is_active,
            /** @var array{amount: string, currency: string, effective_from: string}|null */
            'wholesale_credit' => $price(PriceType::WholesaleCredit),
            /** @var array{amount: string, currency: string, effective_from: string}|null */
            'wholesale_cash' => $price(PriceType::WholesaleCash),
            /** @var array{amount: string, currency: string, effective_from: string}|null */
            'retail_cash' => $price(PriceType::RetailCash),
        ];
    }
}
