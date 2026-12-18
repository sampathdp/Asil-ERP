<?php

namespace App\Modules\Inventory\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Moving weighted-average arithmetic (decision B1). Pure functions on
 * BigDecimal: no floats, every result at 4 decimals rounded HALF_UP.
 *
 * The pool keeps quantity and total value; the average is derived from them
 * when needed, so rounding never accumulates in a stored average.
 */
final class CostCalculator
{
    public const SCALE = 4;

    /**
     * Average cost per unit, or null when the pool is empty.
     */
    public static function average(BigDecimal $poolQuantity, BigDecimal $poolValue): ?BigDecimal
    {
        if (! $poolQuantity->isPositive()) {
            return null;
        }

        return $poolValue->dividedBy($poolQuantity, self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Value leaving the pool for an outbound quantity. Taking the whole pool
     * takes the whole value, so no rounding residue is left on zero stock;
     * the result never exceeds the pool value.
     */
    public static function outboundValue(BigDecimal $quantity, BigDecimal $poolQuantity, BigDecimal $poolValue): BigDecimal
    {
        if ($quantity->isGreaterThanOrEqualTo($poolQuantity)) {
            return $poolValue->toScale(self::SCALE, RoundingMode::HalfUp);
        }

        $value = $quantity->multipliedBy($poolValue)->dividedBy($poolQuantity, self::SCALE, RoundingMode::HalfUp);

        return BigDecimal::min($value, $poolValue->toScale(self::SCALE, RoundingMode::HalfUp));
    }

    /**
     * quantity x unit cost, rounded to 4 decimals.
     */
    public static function extend(BigDecimal $quantity, BigDecimal $unitCost): BigDecimal
    {
        return $quantity->multipliedBy($unitCost)->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Value / quantity, rounded to 4 decimals (zero for a zero quantity).
     */
    public static function unitCost(BigDecimal $value, BigDecimal $quantity): BigDecimal
    {
        if ($quantity->isZero()) {
            return BigDecimal::zero()->toScale(self::SCALE);
        }

        return $value->dividedBy($quantity, self::SCALE, RoundingMode::HalfUp);
    }
}
