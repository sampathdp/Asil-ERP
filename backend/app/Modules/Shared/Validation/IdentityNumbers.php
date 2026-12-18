<?php

namespace App\Modules\Shared\Validation;

/**
 * Format checks for Sri Lankan identifiers (format only, no registry lookup).
 */
final class IdentityNumbers
{
    /**
     * National identity card: old format 9 digits + V/X, new format 12 digits.
     */
    public const NIC_REGEX = '/^(\d{9}[VX]|\d{12})$/';

    public const NIC_MESSAGE = 'Enter a valid NIC number (9 digits followed by V or X, or 12 digits).';

    public static function normalizeNic(mixed $value): mixed
    {
        return is_string($value) ? strtoupper(preg_replace('/\s+/', '', $value) ?? '') : $value;
    }
}
