<?php

namespace App\Modules\System\Enums;

use Carbon\CarbonInterface;

enum SequenceResetPeriod: string
{
    case Never = 'never';
    case Yearly = 'yearly';
    case Monthly = 'monthly';

    /**
     * Counter bucket for a business date (already in the organization timezone).
     */
    public function periodKey(CarbonInterface $date): string
    {
        return match ($this) {
            self::Never => 'all',
            self::Yearly => $date->format('Y'),
            self::Monthly => $date->format('Y-m'),
        };
    }
}
