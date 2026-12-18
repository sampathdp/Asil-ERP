<?php

namespace App\Modules\Pricing\Http\Resources;

use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Current and scheduled prices of one product.
 *
 * @property-read array{product: Product, business_date: string, current: Collection<int, ProductPrice>, scheduled: Collection<int, ProductPrice>} $resource
 */
class ProductPriceSummaryResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'product_id' => $this->resource['product']->ulid,
            /** Business date (organisation time zone) the current prices apply to, YYYY-MM-DD. */
            'business_date' => $this->resource['business_date'],
            /** One entry per price type that has a price. */
            'current' => ProductPriceResource::collection($this->resource['current']),
            /** Future prices, oldest first. */
            'scheduled' => ProductPriceResource::collection($this->resource['scheduled']),
        ];
    }
}
