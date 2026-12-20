<?php

namespace App\Modules\CustomerReturns\Enums;

/**
 * What happens to returned goods that were accepted.
 *  - restock: back into saleable stock at the ORIGINAL dispatch cost
 *  - quarantine / damaged: into a non-saleable location at the original cost, not available to sell
 *  - scrap: into a non-saleable location, then written off through a draft stock adjustment
 */
enum Disposition: string
{
    case Restock = 'restock';
    case Quarantine = 'quarantine';
    case Damaged = 'damaged';
    case Scrap = 'scrap';

    public function needsNonSaleableLocation(): bool
    {
        return $this !== self::Restock;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
