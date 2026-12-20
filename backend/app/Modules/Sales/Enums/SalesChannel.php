<?php

namespace App\Modules\Sales\Enums;

use App\Modules\Pricing\Enums\PriceType;

enum SalesChannel: string
{
    case Wholesale = 'wholesale';
    case Retail = 'retail';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Price list used for a channel and payment terms (ADR-053). Retail is always cash. */
    public function priceType(PaymentTerms $terms): PriceType
    {
        return match ($this) {
            self::Retail => PriceType::RetailCash,
            self::Wholesale => $terms === PaymentTerms::Credit ? PriceType::WholesaleCredit : PriceType::WholesaleCash,
        };
    }
}
