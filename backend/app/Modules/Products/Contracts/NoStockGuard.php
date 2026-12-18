<?php

namespace App\Modules\Products\Contracts;

use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;

/**
 * Default when no stock module is installed: nothing is locked.
 */
final class NoStockGuard implements ProductStockGuard
{
    public function assertUnitChangeAllowed(Product $product): void {}

    public function assertDecimalRuleChangeAllowed(UnitOfMeasure $unit): void {}
}
