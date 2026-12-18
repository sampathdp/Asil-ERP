<?php

namespace App\Modules\Organization\Enums;

enum BranchType: string
{
    case HeadOffice = 'head_office';
    case Warehouse = 'warehouse';
    case Showroom = 'showroom';
    case Outlet = 'outlet';

    public function label(): string
    {
        return match ($this) {
            self::HeadOffice => 'Head office',
            self::Warehouse => 'Warehouse',
            self::Showroom => 'Showroom',
            self::Outlet => 'Outlet',
        };
    }
}
