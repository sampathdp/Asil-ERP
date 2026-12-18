<?php

namespace App\Modules\Products\Contracts;

use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;

/**
 * Lets a stock-keeping module veto catalogue changes that would change the
 * meaning of recorded stock (quantities are kept in the product's unit).
 * Products does not know that module: the default binding allows everything
 * and the Inventory module replaces it.
 */
interface ProductStockGuard
{
    /**
     * Throw when the product's unit of measure may no longer change.
     */
    public function assertUnitChangeAllowed(Product $product): void;

    /**
     * Throw when the unit's "allows decimal" flag may no longer change.
     */
    public function assertDecimalRuleChangeAllowed(UnitOfMeasure $unit): void;
}
