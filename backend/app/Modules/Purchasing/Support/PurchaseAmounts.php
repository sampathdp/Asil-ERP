<?php

namespace App\Modules\Purchasing\Support;

use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Exact decimal arithmetic for purchasing documents (DECIMAL(19,4), HALF_UP).
 * No float is ever involved: inputs are decimal strings.
 */
final class PurchaseAmounts
{
    public const SCALE = 4;

    public static function round(BigDecimal $value): BigDecimal
    {
        return $value->toScale(self::SCALE, RoundingMode::HalfUp);
    }

    public static function str(BigDecimal $value): string
    {
        return (string) self::round($value);
    }

    /**
     * @return array{subtotal: string, tax_amount: string, total: string}
     *
     * @throws BusinessRuleViolation when the discount exceeds the gross amount
     */
    public static function line(string $quantity, string $unitPrice, string $discount, string $taxRate, string $field = 'lines'): array
    {
        $gross = self::round(BigDecimal::of($quantity)->multipliedBy($unitPrice));
        $discountAmount = BigDecimal::of($discount);
        if ($discountAmount->isGreaterThan($gross)) {
            throw new BusinessRuleViolation('A line discount cannot exceed the line amount.', 'DISCOUNT_EXCEEDS_AMOUNT', [
                "{$field}.discount_amount" => ['The discount cannot exceed quantity × unit price.'],
            ]);
        }
        $subtotal = $gross->minus($discountAmount);
        $tax = self::round($subtotal->multipliedBy($taxRate)->dividedBy(100, 8, RoundingMode::HalfUp));

        return [
            'subtotal' => self::str($subtotal),
            'tax_amount' => (string) $tax,
            'total' => self::str($subtotal->plus($tax)),
        ];
    }

    /**
     * @param  iterable<array{subtotal: string, tax_amount: string, total: string, discount_amount: string}>  $lines
     * @return array{subtotal: string, discount_total: string, tax_total: string, total: string}
     */
    public static function totals(iterable $lines): array
    {
        $subtotal = $discount = $tax = $total = BigDecimal::zero();
        foreach ($lines as $line) {
            $subtotal = $subtotal->plus($line['subtotal']);
            $discount = $discount->plus($line['discount_amount']);
            $tax = $tax->plus($line['tax_amount']);
            $total = $total->plus($line['total']);
        }

        return [
            'subtotal' => self::str($subtotal),
            'discount_total' => self::str($discount),
            'tax_total' => self::str($tax),
            'total' => self::str($total),
        ];
    }

    /**
     * @return array{amount: string, currency: string}
     */
    public static function json(string $amount, string $currency): array
    {
        return ['amount' => self::str(BigDecimal::of($amount)), 'currency' => $currency];
    }

    /** Whether quantity has at most 4 decimals and is positive. */
    public static function assertQuantity(string $quantity, string $field): BigDecimal
    {
        $value = BigDecimal::of($quantity);
        if (! $value->isPositive() || $value->strippedOfTrailingZeros()->getScale() > self::SCALE) {
            throw new BusinessRuleViolation('Quantities must be greater than zero with at most 4 decimals.', 'QUANTITY_INVALID', [
                $field => ['Enter a quantity greater than zero with at most 4 decimals.'],
            ]);
        }

        return $value;
    }
}
