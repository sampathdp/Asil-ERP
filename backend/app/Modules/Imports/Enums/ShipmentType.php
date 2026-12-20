<?php

namespace App\Modules\Imports\Enums;

enum ShipmentType: string
{
    case Sea = 'sea';
    case Air = 'air';
    case Road = 'road';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Sea => 'Sea freight',
            self::Air => 'Air freight',
            self::Road => 'Road freight',
            self::Other => 'Other',
        };
    }
}
