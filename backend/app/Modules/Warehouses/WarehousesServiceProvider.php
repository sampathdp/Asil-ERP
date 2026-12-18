<?php

namespace App\Modules\Warehouses;

use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Warehouses\Contracts\NoWarehouseStockGuard;
use App\Modules\Warehouses\Contracts\WarehouseStockGuard;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Policies\OpeningStockBatchPolicy;
use App\Modules\Warehouses\Policies\WarehousePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class WarehousesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Replaced by the Inventory module once it is registered.
        $this->app->bind(WarehouseStockGuard::class, NoWarehouseStockGuard::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(WarehousePermissions::definitions());

        Gate::policy(Warehouse::class, WarehousePolicy::class);
        Gate::policy(OpeningStockBatch::class, OpeningStockBatchPolicy::class);
    }
}
