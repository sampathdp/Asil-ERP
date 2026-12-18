<?php

namespace App\Modules\Pricing\Enums;

enum PriceType: string
{
    case WholesaleCredit = 'wholesale_credit';
    case WholesaleCash = 'wholesale_cash';
    case RetailCash = 'retail_cash';

    public function label(): string
    {
        return match ($this) {
            self::WholesaleCredit => 'Wholesale credit price',
            self::WholesaleCash => 'Wholesale cash price',
            self::RetailCash => 'Retail cash price',
        };
    }
}
