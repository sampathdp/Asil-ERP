<?php

namespace App\Modules\Imports\Enums;

/** Which landed-cost column an allocated charge lands in. */
enum CostGroup: string
{
    case Freight = 'freight';
    case Customs = 'customs';
    case Insurance = 'insurance';
    case Handling = 'handling';
    case Other = 'other';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
