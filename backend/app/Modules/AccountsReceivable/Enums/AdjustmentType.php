<?php

namespace App\Modules\AccountsReceivable\Enums;

enum AdjustmentType: string
{
    case Debit = 'debit';
    case Credit = 'credit';
    case OpeningBalance = 'opening_balance';

    public function entryType(): EntryType
    {
        return match ($this) {
            self::Debit => EntryType::DebitAdjustment,
            self::Credit => EntryType::CreditAdjustment,
            self::OpeningBalance => EntryType::OpeningBalance,
        };
    }
}
