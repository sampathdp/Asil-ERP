<?php

namespace App\Modules\Inventory\Enums;

/**
 * Why stock was adjusted (decision B14). "other" needs a note.
 */
enum AdjustmentReason: string
{
    case CountVariance = 'count_variance';
    case Damaged = 'damaged';
    case Expired = 'expired';
    case LostOrStolen = 'lost_or_stolen';
    case Found = 'found';
    case DataCorrection = 'data_correction';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CountVariance => 'Stock count variance',
            self::Damaged => 'Damaged',
            self::Expired => 'Expired',
            self::LostOrStolen => 'Lost or stolen',
            self::Found => 'Found',
            self::DataCorrection => 'Data entry correction',
            self::Other => 'Other',
        };
    }
}
