<?php

namespace App\Modules\Suppliers\Http\Rules;

use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An ISO 4217 alphabetic currency code known to brick/money (the same library
 * that holds the ERP's money values). No exchange rates are involved.
 */
final class IsoCurrencyCode implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            $fail('Use a three-letter ISO currency code such as LKR or USD.');

            return;
        }

        try {
            Currency::of($value);
        } catch (UnknownCurrencyException) {
            $fail("{$value} is not a recognised currency code.");
        }
    }
}
