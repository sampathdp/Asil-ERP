<?php

namespace App\Modules\Warehouses\Contracts;

use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;

/**
 * Default when no stock module is installed: nothing is locked.
 */
final class NoWarehouseStockGuard implements WarehouseStockGuard
{
    public function assertBranchChangeAllowed(Warehouse $warehouse): void {}

    public function assertCanDeactivateWarehouse(Warehouse $warehouse): void {}

    public function assertCanDeactivateLocation(WarehouseLocation $location): void {}

    public function assertCanChangeSaleability(WarehouseLocation $location): void {}
}
