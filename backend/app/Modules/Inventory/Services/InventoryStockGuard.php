<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Products\Contracts\ProductStockGuard;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Warehouses\Contracts\WarehouseStockGuard;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;

/**
 * Refuses master-data changes that would corrupt recorded stock: a product's
 * unit (quantities are kept in it), a unit's decimal rule, a warehouse's
 * branch (postings carry it), and deactivating places that hold stock
 * (decision B16).
 */
final class InventoryStockGuard implements ProductStockGuard, WarehouseStockGuard
{
    public function assertUnitChangeAllowed(Product $product): void
    {
        if (StockMovement::query()->where('product_id', $product->id)->exists()) {
            throw new BusinessRuleViolation(
                'Stock of this product has been recorded in its current unit; the unit can no longer change.',
                'UNIT_LOCKED_BY_STOCK',
                ['unit_of_measure_id' => ['The unit is locked because stock was recorded in it.']],
            );
        }
    }

    public function assertDecimalRuleChangeAllowed(UnitOfMeasure $unit): void
    {
        if (StockMovement::query()->where('unit_of_measure_id', $unit->id)->exists()) {
            throw new BusinessRuleViolation(
                'Stock has been recorded in this unit; whether it allows decimals can no longer change.',
                'UNIT_LOCKED_BY_STOCK',
                ['allows_decimal' => ['Locked because stock was recorded in this unit.']],
            );
        }
    }

    public function assertBranchChangeAllowed(Warehouse $warehouse): void
    {
        if (StockMovement::query()->where('warehouse_id', $warehouse->id)->exists()) {
            throw new BusinessRuleViolation(
                'Stock has been posted in this warehouse; it can no longer move to another branch.',
                'WAREHOUSE_BRANCH_LOCKED_BY_STOCK',
                ['branch_id' => ['Locked because stock was posted in this warehouse.']],
            );
        }
    }

    public function assertCanDeactivateWarehouse(Warehouse $warehouse): void
    {
        $holdsStock = StockBalance::query()->where('warehouse_id', $warehouse->id)->where('quantity_on_hand', '>', 0)->exists();
        $openTransfers = StockTransfer::query()
            ->where(fn ($query) => $query->where('source_warehouse_id', $warehouse->id)->orWhere('destination_warehouse_id', $warehouse->id))
            ->whereIn('status', [StockTransferStatus::Approved, StockTransferStatus::Dispatched, StockTransferStatus::PartiallyReceived])
            ->exists();

        if ($holdsStock || $openTransfers) {
            throw new BusinessRuleViolation(
                'The warehouse still holds stock or has open transfers. Move or adjust the stock first.',
                'WAREHOUSE_HAS_STOCK',
            );
        }
    }

    /** Changing whether a location counts as sellable stock would silently change availability, so it needs an empty location. */
    public function assertCanChangeSaleability(WarehouseLocation $location): void
    {
        if (StockBalance::query()->where('warehouse_location_id', $location->id)->where('quantity_on_hand', '>', 0)->exists()) {
            throw new BusinessRuleViolation(
                'The location still holds stock. Move or adjust the stock before changing whether it is saleable.',
                'LOCATION_HAS_STOCK',
                ['is_saleable' => ['The location still holds stock.']],
            );
        }
    }

    public function assertCanDeactivateLocation(WarehouseLocation $location): void
    {
        if (StockBalance::query()->where('warehouse_location_id', $location->id)->where('quantity_on_hand', '>', 0)->exists()) {
            throw new BusinessRuleViolation(
                'The location still holds stock. Move or adjust the stock first.',
                'LOCATION_HAS_STOCK',
                ['is_active' => ['The location still holds stock.']],
            );
        }
    }
}
