<?php

namespace App\Modules\Suppliers\Enums;

enum SupplierType: string
{
    case Local = 'local';
    case Foreign = 'foreign';
    case Manufacturer = 'manufacturer';
    case Distributor = 'distributor';
    case ImportAgent = 'import_agent';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Local => 'Local supplier',
            self::Foreign => 'Foreign supplier',
            self::Manufacturer => 'Manufacturer',
            self::Distributor => 'Distributor',
            self::ImportAgent => 'Import agent',
            self::Other => 'Other',
        };
    }
}
