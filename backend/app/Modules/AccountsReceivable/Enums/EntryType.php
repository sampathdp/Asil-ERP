<?php

namespace App\Modules\AccountsReceivable\Enums;

/**
 * Kinds of customer subledger entry. Receivables convention: a DEBIT increases
 * what the customer owes, a CREDIT reduces it. A negative balance is a
 * customer credit (advance or unapplied credit note).
 */
enum EntryType: string
{
    case OpeningBalance = 'opening_balance';
    case SalesInvoice = 'sales_invoice';
    case CreditNote = 'credit_note';
    case Payment = 'payment';
    case DebitAdjustment = 'debit_adjustment';
    case CreditAdjustment = 'credit_adjustment';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::OpeningBalance => 'Opening balance',
            self::SalesInvoice => 'Sales invoice',
            self::CreditNote => 'Customer credit note',
            self::Payment => 'Customer payment',
            self::DebitAdjustment => 'Debit adjustment',
            self::CreditAdjustment => 'Credit adjustment',
            self::Reversal => 'Reversal',
        };
    }

    /** A reversal takes the opposite direction of the entry it reverses, so it has none of its own. */
    public function direction(): ?Direction
    {
        return match ($this) {
            self::OpeningBalance, self::SalesInvoice, self::DebitAdjustment => Direction::Debit,
            self::CreditNote, self::Payment, self::CreditAdjustment => Direction::Credit,
            self::Reversal => null,
        };
    }
}
