<?php

namespace App\Modules\Inventory;

use App\Modules\Inventory\Console\ReconcileInventory;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Policies\OpeningStockPostingPolicy;
use App\Modules\Inventory\Policies\StockAdjustmentPolicy;
use App\Modules\Inventory\Policies\StockLedgerPolicy;
use App\Modules\Inventory\Policies\StockTransferPolicy;
use App\Modules\Inventory\Services\InventoryStockGuard;
use App\Modules\Products\Contracts\ProductStockGuard;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Warehouses\Contracts\WarehouseStockGuard;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Registered after Products and Warehouses: replaces their permissive guards.
        $this->app->bind(ProductStockGuard::class, InventoryStockGuard::class);
        $this->app->bind(WarehouseStockGuard::class, InventoryStockGuard::class);
    }

    public function boot(PermissionRegistry $permissions): void
    {
        $permissions->register(InventoryPermissions::definitions());

        Gate::policy(StockAdjustment::class, StockAdjustmentPolicy::class);
        Gate::policy(StockTransfer::class, StockTransferPolicy::class);
        Gate::policy(StockPosting::class, StockLedgerPolicy::class);
        Gate::policy(StockMovement::class, StockLedgerPolicy::class);

        // Opening stock batches belong to the Warehouses module (its policy);
        // posting and reversing them are inventory abilities.
        Gate::define('postOpeningStock', [OpeningStockPostingPolicy::class, 'post']);
        Gate::define('reverseOpeningStock', [OpeningStockPostingPolicy::class, 'reverse']);

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileInventory::class]);
        }
    }
}
