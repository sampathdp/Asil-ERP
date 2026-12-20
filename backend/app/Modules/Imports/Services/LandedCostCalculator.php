<?php

namespace App\Modules\Imports\Services;

use App\Modules\Imports\Enums\AllocationMethod;
use App\Modules\Imports\Enums\CapitalizationClass;
use App\Modules\Imports\Enums\CostGroup;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The landed-cost allocation. Pure: takes plain item and charge arrays and
 * returns the per-charge allocations and per-item breakdown; the caller
 * stores them with the inputs as the snapshot that makes them reproducible.
 *
 * Every charge is allocated on its own method over every shipment item, so
 * freight can follow weight while duty follows value. Allocated parts always
 * add up to the charge exactly (AllocationEngine). Only charges whose
 * classification enters inventory cost are added to the item cost; the
 * others are reported as excluded.
 */
final class LandedCostCalculator
{
    /**
     * @param  list<array{id: int, quantity: string, purchase_cost: string, weight: string|null, volume: string|null}>  $items
     * @param  list<array{id: int, base_amount: string, method: AllocationMethod, class: CapitalizationClass, group: CostGroup, manual: array<int, string>|null}>  $costs  manual: item id => amount
     * @return array{
     *     allocations: list<array{cost_id: int, item_id: int, method: AllocationMethod, basis: BigDecimal, amount: BigDecimal, rounding: BigDecimal, capitalized: bool}>,
     *     lines: array<int, array<string, BigDecimal>>,
     *     totals: array<string, BigDecimal>
     * }
     */
    public function calculate(array $items, array $costs): array
    {
        if ($items === []) {
            throw new BusinessRuleViolation('The shipment has no items to allocate costs over.', 'NO_SHIPMENT_ITEMS');
        }

        $zero = BigDecimal::zero()->toScale(AllocationEngine::SCALE);
        $lines = [];
        $itemIds = [];
        foreach ($items as $item) {
            $itemIds[] = $item['id'];
            $lines[$item['id']] = [
                'quantity' => BigDecimal::of($item['quantity']),
                'purchase_cost' => BigDecimal::of($item['purchase_cost'])->toScale(AllocationEngine::SCALE, RoundingMode::HalfUp),
                'freight' => $zero, 'customs' => $zero, 'insurance' => $zero, 'other' => $zero,
                'allocated_total' => $zero, 'excluded_total' => $zero,
            ];
        }

        $allocations = [];
        $rounding = $zero;
        foreach ($costs as $cost) {
            $amount = BigDecimal::of($cost['base_amount'])->toScale(AllocationEngine::SCALE, RoundingMode::HalfUp);
            $parts = $this->split($cost, $amount, $items);
            $capitalized = $cost['class']->entersInventoryCost();

            foreach ($parts as $itemId => $part) {
                $allocations[] = [
                    'cost_id' => $cost['id'],
                    'item_id' => $itemId,
                    'method' => $cost['method'],
                    'basis' => $part['basis'],
                    'amount' => $part['amount'],
                    'rounding' => $part['rounding'],
                    'capitalized' => $capitalized,
                ];
                if ($capitalized) {
                    $column = match ($cost['group']) {
                        CostGroup::Freight => 'freight',
                        CostGroup::Customs => 'customs',
                        CostGroup::Insurance => 'insurance',
                        default => 'other',
                    };
                    $lines[$itemId][$column] = $lines[$itemId][$column]->plus($part['amount']);
                    $lines[$itemId]['allocated_total'] = $lines[$itemId]['allocated_total']->plus($part['amount']);
                    $rounding = $rounding->plus($part['rounding']);
                } else {
                    $lines[$itemId]['excluded_total'] = $lines[$itemId]['excluded_total']->plus($part['amount']);
                }
            }
        }

        $totals = ['purchase' => $zero, 'capitalized' => $zero, 'excluded' => $zero, 'rounding' => $rounding, 'landed' => $zero];
        foreach ($lines as $id => $line) {
            $line['total_landed_cost'] = $line['purchase_cost']->plus($line['allocated_total']);
            $line['landed_unit_cost'] = CostCalculator::unitCost($line['total_landed_cost'], $line['quantity']);
            $lines[$id] = $line;
            $totals['purchase'] = $totals['purchase']->plus($line['purchase_cost']);
            $totals['capitalized'] = $totals['capitalized']->plus($line['allocated_total']);
            $totals['excluded'] = $totals['excluded']->plus($line['excluded_total']);
            $totals['landed'] = $totals['landed']->plus($line['total_landed_cost']);
        }

        return ['allocations' => $allocations, 'lines' => $lines, 'totals' => $totals];
    }

    /**
     * @param  array{id: int, base_amount: string, method: AllocationMethod, class: CapitalizationClass, group: CostGroup, manual: array<int, string>|null}  $cost
     * @param  list<array{id: int, quantity: string, purchase_cost: string, weight: string|null, volume: string|null}>  $items
     * @return array<int, array{basis: BigDecimal, amount: BigDecimal, rounding: BigDecimal}>
     */
    private function split(array $cost, BigDecimal $amount, array $items): array
    {
        if ($cost['method'] === AllocationMethod::Manual) {
            return $this->manual($cost, $amount, $items);
        }

        $basis = [];
        $missing = [];
        foreach ($items as $item) {
            $value = match ($cost['method']) {
                AllocationMethod::Value => BigDecimal::of($item['purchase_cost']),
                AllocationMethod::Quantity => BigDecimal::of($item['quantity']),
                AllocationMethod::Weight => $item['weight'] === null ? null : BigDecimal::of($item['weight']),
                AllocationMethod::Volume => $item['volume'] === null ? null : BigDecimal::of($item['volume']),
                default => BigDecimal::one(),
            };
            if ($value === null) {
                $missing[] = $item['id'];

                continue;
            }
            $basis[$item['id']] = $value;
        }

        if ($missing !== []) {
            throw new BusinessRuleViolation(
                "A charge is allocated by {$cost['method']->value}, but some shipment items have no {$cost['method']->value} recorded.",
                'ALLOCATION_BASIS_MISSING',
                ['costs' => ["Record the {$cost['method']->value} of every shipment item or choose another allocation method."]],
            );
        }
        $sum = array_reduce($basis, fn (BigDecimal $carry, BigDecimal $v) => $carry->plus($v), BigDecimal::zero());
        if (! $sum->isPositive()) {
            throw new BusinessRuleViolation("The {$cost['method']->value} basis of the shipment adds up to zero.", 'ALLOCATION_BASIS_MISSING');
        }

        $parts = AllocationEngine::allocate($amount, $basis);
        $result = [];
        foreach ($parts as $itemId => $part) {
            $result[$itemId] = ['basis' => $basis[$itemId]->toScale(6, RoundingMode::HalfUp), 'amount' => $part['amount'], 'rounding' => $part['rounding']];
        }

        return $result;
    }

    /**
     * @param  array{id: int, base_amount: string, method: AllocationMethod, class: CapitalizationClass, group: CostGroup, manual: array<int, string>|null}  $cost
     * @param  list<array{id: int, quantity: string, purchase_cost: string, weight: string|null, volume: string|null}>  $items
     * @return array<int, array{basis: BigDecimal, amount: BigDecimal, rounding: BigDecimal}>
     */
    private function manual(array $cost, BigDecimal $amount, array $items): array
    {
        $manual = $cost['manual'] ?? [];
        $sum = BigDecimal::zero();
        $result = [];
        foreach ($items as $item) {
            $part = BigDecimal::of($manual[$item['id']] ?? '0')->toScale(AllocationEngine::SCALE, RoundingMode::HalfUp);
            if ($part->isNegative()) {
                throw new BusinessRuleViolation('Manual allocations cannot be negative.', 'MANUAL_ALLOCATION_INVALID');
            }
            $sum = $sum->plus($part);
            $result[$item['id']] = ['basis' => $part->toScale(6), 'amount' => $part, 'rounding' => BigDecimal::zero()->toScale(AllocationEngine::SCALE)];
        }
        if (! $sum->isEqualTo($amount)) {
            throw new BusinessRuleViolation(
                "The manual allocation adds up to {$sum} but the charge is {$amount}.",
                'MANUAL_ALLOCATION_MISMATCH',
                ['costs' => ['Manual allocations must add up exactly to the charge.']],
            );
        }

        return $result;
    }
}
