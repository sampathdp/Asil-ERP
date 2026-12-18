<?php

namespace App\Modules\Warehouses\Enums;

enum LocationType: string
{
    case Zone = 'zone';
    case Aisle = 'aisle';
    case Rack = 'rack';
    case Shelf = 'shelf';
    case Bin = 'bin';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
