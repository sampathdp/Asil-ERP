<?php

namespace App\Modules\Imports\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Splits one amount over several bases so that the parts add up to the amount
 * exactly (largest-remainder method at 4 decimals). Pure decimal arithmetic,
 * no floats, fully deterministic:
 *
 *  1. every part is its exact share rounded DOWN to 4 decimals;
 *  2. the leftover (a whole number of 0.0001 steps, always smaller than the
 *     number of parts) goes one step at a time to the parts with the largest
 *     discarded fraction; equal fractions go to the lower key first.
 *
 * Nothing is lost or created: sum(parts) === amount.
 */
final class AllocationEngine
{
    public const SCALE = 4;

    /**
     * @param  array<int, BigDecimal>  $basis  key => non-negative basis value (at least one positive)
     * @return array<int, array{amount: BigDecimal, rounding: BigDecimal}> in key order
     */
    public static function allocate(BigDecimal $total, array $basis): array
    {
        if ($total->isNegative()) {
            throw new InvalidArgumentException('Only non-negative amounts can be allocated.');
        }
        $total = $total->toScale(self::SCALE, RoundingMode::HalfUp);
        $sum = BigDecimal::zero();
        foreach ($basis as $value) {
            if ($value->isNegative()) {
                throw new InvalidArgumentException('Allocation bases cannot be negative.');
            }
            $sum = $sum->plus($value);
        }
        if (! $sum->isPositive()) {
            throw new InvalidArgumentException('The allocation basis adds up to zero.');
        }

        ksort($basis);
        $floors = [];
        $fractions = [];
        $allocated = BigDecimal::zero();
        foreach ($basis as $key => $value) {
            $numerator = $total->multipliedBy($value);
            $floor = $numerator->dividedBy($sum, self::SCALE, RoundingMode::Down);
            // Discarded part, exact to 12 decimals, used only to rank who gets the leftover.
            $exact = $numerator->dividedBy($sum, self::SCALE + 8, RoundingMode::Down);
            $floors[$key] = $floor;
            $fractions[$key] = $exact->minus($floor);
            $allocated = $allocated->plus($floor);
        }

        $step = BigDecimal::of('0.0001');
        $steps = $total->minus($allocated)->dividedBy($step, 0, RoundingMode::Unnecessary)->toInt();

        $order = array_keys($fractions);
        usort($order, function (int $a, int $b) use ($fractions): int {
            $byFraction = $fractions[$b]->compareTo($fractions[$a]);

            return $byFraction !== 0 ? $byFraction : $a <=> $b;
        });

        $result = [];
        foreach (array_keys($basis) as $key) {
            $result[$key] = ['amount' => $floors[$key], 'rounding' => BigDecimal::zero()->toScale(self::SCALE)];
        }
        foreach (array_slice($order, 0, $steps) as $key) {
            $result[$key]['amount'] = $result[$key]['amount']->plus($step);
            $result[$key]['rounding'] = $step;
        }

        return $result;
    }
}
