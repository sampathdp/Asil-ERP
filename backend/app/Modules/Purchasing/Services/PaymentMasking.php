<?php

namespace App\Modules\Purchasing\Services;

final class PaymentMasking
{
    /** Last four characters only (e.g. "••••1234"); null stays null. */
    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return '••••'.substr($value, -4);
    }
}
