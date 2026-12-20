<?php

namespace App\Modules\Imports\Enums;

enum CostStatus: string
{
    case Active = 'active';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
