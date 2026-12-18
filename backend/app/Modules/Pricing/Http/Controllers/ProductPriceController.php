<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Pricing\Actions\SetProductPrices;
use App\Modules\Pricing\Http\Requests\SetProductPricesRequest;
use App\Modules\Pricing\Http\Resources\PriceListEntryResource;
use App\Modules\Pricing\Http\Resources\ProductPriceResource;
use App\Modules\Pricing\Http\Resources\ProductPriceSummaryResource;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Pricing\Services\PriceResolver;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ProductPriceController extends Controller
{
    /**
     * Price list: products with their current prices.
     *
     * Search: part number (normalised prefix) or description. Filters: filter[category_id],
     * filter[is_active] (1/0). Sort: part_number, description.
     */
    public function priceList(Request $request, PriceResolver $resolver): AnonymousResourceCollection
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        $products = ListQuery::for(Product::query()->where('organization_id', $user->organizationId()), $request)
            ->searchUsing(function (Builder $query, string $term): void {
                $normalized = Product::normalizePartNumber($term);
                if ($normalized !== '') {
                    $query->orWhere('part_number_normalized', 'like', ListQuery::likeEscape($normalized).'%');
                }
                $query->orWhere('description', 'like', '%'.ListQuery::likeEscape($term).'%');
            })
            ->filters([
                'is_active' => 'is_active',
                'category_id' => fn (Builder $query, string $ulid) => $query->whereIn('category_id', ProductCategory::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['part_number' => 'part_number_normalized', 'description' => 'description'], ['part_number'])
            ->paginate();

        $prices = $resolver->currentFor(
            array_map(fn (Product $product) => $product->id, $products->items()),
            $resolver->businessDate($user->organizationId()),
        );
        foreach ($products->items() as $product) {
            $product->setRelation('currentPrices', $prices->get($product->id, collect()));
        }

        return PriceListEntryResource::collection($products);
    }

    /**
     * Current and scheduled prices of a product.
     */
    public function show(Product $product, PriceResolver $resolver): ProductPriceSummaryResource
    {
        Gate::authorize('viewPrices', $product);

        $date = $resolver->businessDate($product->organization_id);

        return ProductPriceSummaryResource::make([
            'product' => $product,
            'business_date' => $date,
            'current' => $resolver->currentFor([$product->id], $date)->get($product->id, collect())->values(),
            'scheduled' => $resolver->scheduled($product, $date),
        ]);
    }

    /**
     * Price history of a product (newest first).
     *
     * Filters: filter[price_type]. Sort: effective_from, created_at.
     */
    public function history(Request $request, Product $product): AnonymousResourceCollection
    {
        Gate::authorize('viewPrices', $product);

        $history = ListQuery::for(ProductPrice::query()->where('product_id', $product->id)->with('creator:id,ulid,name'), $request)
            ->filters(['price_type' => 'price_type'])
            ->sorts(['effective_from' => 'effective_from', 'created_at' => 'created_at'], ['-effective_from', '-created_at'])
            ->paginate();

        return ProductPriceResource::collection($history);
    }

    /**
     * Set new prices for a product (new versions; history is kept).
     */
    public function store(SetProductPricesRequest $request, Product $product, SetProductPrices $action, PriceResolver $resolver): JsonResponse
    {
        Gate::authorize('updatePrices', $product);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $action->handle(
            $user,
            $product,
            $request->prices(),
            $request->validated('effective_from'),
            $request->validated('reason'),
        );

        $date = $resolver->businessDate($product->organization_id);

        return ProductPriceSummaryResource::make([
            'product' => $product,
            'business_date' => $date,
            'current' => $resolver->currentFor([$product->id], $date)->get($product->id, collect())->values(),
            'scheduled' => $resolver->scheduled($product, $date),
        ])->withMessage('Prices updated.')->response()->setStatusCode(201);
    }
}
