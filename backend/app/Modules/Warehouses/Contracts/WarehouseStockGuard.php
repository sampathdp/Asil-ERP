<?php

namespace App\Modules\Warehouses\Contracts;

use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;

/**
 * Lets a stock-keeping module veto warehouse changes that would orphan or
 * misattribute recorded stock. The default binding allows everything; the
 * Inventory module replaces it.
 */
interface WarehouseStockGuard
{
    /**
     * Throw when the warehouse may no longer move to another branch.
     */
    public function assertBranchChangeAllowed(Warehouse $warehouse): void;

    /**
     * Throw when the warehouse still holds (or expects) stock.
     */
    public function assertCanDeactivateWarehouse(Warehouse $warehouse): void;

    /**
     * Throw when the location still holds stock.
     */
    public function assertCanDeactivateLocation(WarehouseLocation $location): void;
}
