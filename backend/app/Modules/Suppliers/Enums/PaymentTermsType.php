<?php

namespace App\Modules\Suppliers\Enums;

enum PaymentTermsType: string
{
    case CashBeforeDelivery = 'cash_before_delivery';
    case CashOnDelivery = 'cash_on_delivery';
    case Credit = 'credit';
    case AdvancePayment = 'advance_payment';
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::CashBeforeDelivery => 'Cash before delivery',
            self::CashOnDelivery => 'Cash on delivery',
            self::Credit => 'Credit',
            self::AdvancePayment => 'Advance payment',
            self::Custom => 'Custom terms',
        };
    }

    public function isCredit(): bool
    {
        return $this === self::Credit;
    }
}
