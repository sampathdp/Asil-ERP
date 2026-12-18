<?php

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Casts\MoneyCast;
use Brick\Math\RoundingMode;
use Brick\Money\Money;

/**
 * Money input/output for the API. Amounts travel as decimal strings
 * ("1250.5000") and become Brick\Money\Money without passing through float.
 */
final class Amounts
{
    /**
     * Non-negative decimal string, at most 15 integer digits and 4 decimals
     * (fits DECIMAL(19,4)).
     */
    public const REGEX = '/^\d{1,15}(\.\d{1,4})?$/';

    public const MESSAGE = 'Enter an amount with at most 4 decimal places, for example 1250.00.';

    public static function parse(string $amount, string $currency): Money
    {
        return Money::of($amount, $currency, MoneyCast::context(), RoundingMode::Unnecessary);
    }

    /**
     * @return array{amount: string, currency: string}|null
     */
    public static function toJson(?Money $money): ?array
    {
        if ($money === null) {
            return null;
        }

        return [
            'amount' => (string) $money->getAmount()->toScale(MoneyCast::STORAGE_SCALE),
            'currency' => $money->getCurrency()->getCurrencyCode(),
        ];
    }
}
