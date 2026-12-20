<?php

namespace App\Modules\Imports\Enums;

/**
 * Accounting classification of an import charge (ADR-050). Only the first two
 * classes enter inventory cost; the rest are reported but never capitalised.
 * The class on a charge is a reviewable default, not an accounting ruling:
 * an authorised user confirms or changes it before a calculation can be
 * submitted.
 */
enum CapitalizationClass: string
{
    case Capitalized = 'capitalized';
    case NonRecoverableTax = 'non_recoverable_tax';
    case RecoverableTax = 'recoverable_tax';
    case Expense = 'expense';
    case Financial = 'financial';

    public function entersInventoryCost(): bool
    {
        return $this === self::Capitalized || $this === self::NonRecoverableTax;
    }

    public function label(): string
    {
        return match ($this) {
            self::Capitalized => 'Capitalised (inventory cost)',
            self::NonRecoverableTax => 'Non-recoverable tax / duty (inventory cost)',
            self::RecoverableTax => 'Recoverable tax (excluded)',
            self::Expense => 'Operating expense (excluded)',
            self::Financial => 'Financial charge (excluded)',
        };
    }
}
