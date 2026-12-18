<?php

namespace App\Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Products\Actions\SaveProductCategory;
use App\Modules\Products\Http\Requests\SaveProductCategoryRequest;
use App\Modules\Products\Http\Resources\ProductCategoryResource;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class ProductCategoryController extends Controller
{
    /**
     * List product categories.
     *
     * Search: code, name. Filters: filter[is_active] (1/0), filter[parent_id] (public id, or
     * "none" for top-level categories). Sort: name, code.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ProductCategory::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $categories = ListQuery::for(
            ProductCategory::query()->where('organization_id', $user->organizationId())->with('parent'),
            $request,
        )
            ->searchable(['code', 'name'])
            ->filters([
                'is_active' => 'is_active',
                'parent_id' => fn (Builder $query, string $ulid) => $ulid === 'none'
                    ? $query->whereNull('parent_id')
                    : $query->whereIn('parent_id', ProductCategory::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['name' => 'name', 'code' => 'code'], ['name'])
            ->paginate();

        return ProductCategoryResource::collection($categories);
    }

    /**
     * Create a product category.
     */
    public function store(SaveProductCategoryRequest $request, SaveProductCategory $action): ProductCategoryResource
    {
        Gate::authorize('create', ProductCategory::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $category = $action->create($user->organizationId(), $request->validated());

        return ProductCategoryResource::make($category->load('parent'))->withMessage('Category created.');
    }

    /**
     * Update a product category.
     */
    public function update(SaveProductCategoryRequest $request, ProductCategory $productCategory, SaveProductCategory $action): ProductCategoryResource
    {
        Gate::authorize('update', $productCategory);

        $category = $action->update($productCategory, $request->validated());

        return ProductCategoryResource::make($category->load('parent'))->withMessage('Category updated.');
    }
}
