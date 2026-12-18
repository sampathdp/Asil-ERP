<?php

namespace App\Modules\Shared\Casts;

use Brick\Math\RoundingMode;
use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Maps a DECIMAL(19,4) amount column + a CHAR(3) ISO-4217 currency column to a
 * Brick\Money\Money value with 4 decimal places of storage precision.
 *
 *   protected function casts(): array {
 *       return ['total' => MoneyCast::class.':currency_code'];
 *   }
 *
 * Values are never converted through float. Assigning Money in a different
 * currency than the row's currency is rejected (no implicit FX conversion).
 *
 * @implements CastsAttributes<Money, mixed>
 */
final class MoneyCast implements CastsAttributes
{
    public const STORAGE_SCALE = 4;

    public function __construct(private readonly string $currencyColumn = 'currency_code') {}

    public static function context(): CustomContext
    {
        return new CustomContext(self::STORAGE_SCALE);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        if ($value === null) {
            return null;
        }

        $currency = $attributes[$this->currencyColumn] ?? null;

        if (! is_string($currency) || $currency === '') {
            throw new InvalidArgumentException("Missing currency column [{$this->currencyColumn}] for money attribute [{$key}].");
        }

        return Money::of((string) $value, $currency, self::context(), RoundingMode::Unnecessary);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        if (! $value instanceof Money) {
            throw new InvalidArgumentException("Money attribute [{$key}] must be assigned a Brick\\Money\\Money instance.");
        }

        $currency = $value->getCurrency()->getCurrencyCode();
        $existing = $attributes[$this->currencyColumn] ?? null;

        if (is_string($existing) && $existing !== '' && $existing !== $currency) {
            throw new InvalidArgumentException("Cannot assign {$currency} to [{$key}] of a {$existing} record without an explicit conversion.");
        }

        return [
            $key => (string) $value->getAmount()->toScale(self::STORAGE_SCALE, RoundingMode::HalfUp),
            $this->currencyColumn => $currency,
        ];
    }
}
