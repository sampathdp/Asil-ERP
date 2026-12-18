<?php

namespace App\Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Products\Actions\SaveProduct;
use App\Modules\Products\Data\ProductData;
use App\Modules\Products\Http\Requests\SaveProductRequest;
use App\Modules\Products\Http\Resources\ProductResource;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    private const RELATIONS = ['category', 'unit'];

    /**
     * List products.
     *
     * Search: part number (ignoring spaces and punctuation, prefix match), description,
     * exact barcode. Filters: filter[category_id], filter[unit_of_measure_id] (public ids),
     * filter[is_active] (1/0). Sort: part_number, description, created_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Product::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $products = ListQuery::for(
            Product::query()->where('organization_id', $user->organizationId())->with(self::RELATIONS),
            $request,
        )
            ->searchUsing(function (Builder $query, string $term): void {
                $normalized = Product::normalizePartNumber($term);
                if ($normalized !== '') {
                    $query->orWhere('part_number_normalized', 'like', ListQuery::likeEscape($normalized).'%');
                }
                $query->orWhere('description', 'like', '%'.ListQuery::likeEscape($term).'%')
                    ->orWhere('barcode', $term);
            })
            ->filters([
                'is_active' => 'is_active',
                'category_id' => fn (Builder $query, string $ulid) => $query->whereIn('category_id', ProductCategory::query()->select('id')->where('ulid', $ulid)),
                'unit_of_measure_id' => fn (Builder $query, string $ulid) => $query->whereIn('unit_of_measure_id', UnitOfMeasure::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['part_number' => 'part_number_normalized', 'description' => 'description', 'created_at' => 'created_at'], ['part_number'])
            ->paginate();

        return ProductResource::collection($products);
    }

    /**
     * Create a product.
     */
    public function store(SaveProductRequest $request, SaveProduct $action): ProductResource
    {
        Gate::authorize('create', Product::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $product = $action->create($user, ProductData::fromValidated($request->validated()));

        return ProductResource::make($product->load(self::RELATIONS))->withMessage('Product created.');
    }

    /**
     * Show a product.
     */
    public function show(Product $product): ProductResource
    {
        Gate::authorize('view', $product);

        return ProductResource::make($product->load(self::RELATIONS));
    }

    /**
     * Update a product.
     */
    public function update(SaveProductRequest $request, Product $product, SaveProduct $action): ProductResource
    {
        Gate::authorize('update', $product);

        $product = $action->update($product, ProductData::fromValidated($request->validated()));

        return ProductResource::make($product->load(self::RELATIONS))->withMessage('Product updated.');
    }

    /**
     * Deactivate a product (no longer sold or stocked).
     */
    public function deactivate(Product $product, SaveProduct $action): ProductResource
    {
        Gate::authorize('changeStatus', $product);

        return ProductResource::make($action->setActive($product, false)->load(self::RELATIONS))->withMessage('Product deactivated.');
    }

    /**
     * Re-activate a product.
     */
    public function activate(Product $product, SaveProduct $action): ProductResource
    {
        Gate::authorize('changeStatus', $product);

        return ProductResource::make($action->setActive($product, true)->load(self::RELATIONS))->withMessage('Product activated.');
    }

    /**
     * Change history of a product (newest first).
     */
    public function history(Request $request, Product $product, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $product);

        return RecordHistoryResource::collection($trail->for($product, $request));
    }
}
