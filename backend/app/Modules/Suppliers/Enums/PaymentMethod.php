<?php

namespace App\Modules\Suppliers\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Cheque = 'cheque';
    case BankTransfer = 'bank_transfer';
    case Telegraphic = 'telegraphic_transfer';
    case LetterOfCredit = 'letter_of_credit';
    case Card = 'card';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Cheque => 'Cheque',
            self::BankTransfer => 'Bank transfer',
            self::Telegraphic => 'Telegraphic transfer (TT)',
            self::LetterOfCredit => 'Letter of credit',
            self::Card => 'Card',
            self::Other => 'Other',
        };
    }
}
