<?php

namespace App\Modules\Products;

use App\Modules\Products\Contracts\NoStockGuard;
use App\Modules\Products\Contracts\ProductStockGuard;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Products\Policies\CatalogEntryPolicy;
use App\Modules\Products\Policies\ProductPolicy;
use App\Modules\Shared\Authorization\PermissionRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class ProductsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Replaced by the Inventory module once it is registered.
        $this->app->bind(ProductStockGuard::class, NoStockGuard::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(ProductPermissions::definitions());

        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductCategory::class, CatalogEntryPolicy::class);
        Gate::policy(UnitOfMeasure::class, CatalogEntryPolicy::class);
    }
}
