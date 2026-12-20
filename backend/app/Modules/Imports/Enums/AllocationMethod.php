<?php

namespace App\Modules\Imports\Enums;

enum AllocationMethod: string
{
    case Value = 'value';
    case Quantity = 'quantity';
    case Weight = 'weight';
    case Volume = 'volume';
    case Equal = 'equal';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Value => 'By product value',
            self::Quantity => 'By quantity',
            self::Weight => 'By weight',
            self::Volume => 'By volume',
            self::Equal => 'Equal',
            self::Manual => 'Manual',
        };
    }
}
