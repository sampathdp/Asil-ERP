<?php

namespace App\Modules\Suppliers\Enums;

/**
 * Kinds of supplier sub-ledger entry. Payables convention: a CREDIT increases
 * what we owe the supplier, a DEBIT reduces it. Which types may be posted is a
 * configuration switch (erp.suppliers.ledger.enabled_entry_types) that the
 * stage owning the source document turns on; none is enabled in Stage 2.2.
 */
enum LedgerEntryType: string
{
    case OpeningBalance = 'opening_balance';
    case PurchaseInvoice = 'purchase_invoice';
    case Payment = 'payment';
    case CreditNote = 'credit_note';
    case SupplierReturn = 'supplier_return';
    case DebitAdjustment = 'debit_adjustment';
    case CreditAdjustment = 'credit_adjustment';
    case Reversal = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::OpeningBalance => 'Opening balance',
            self::PurchaseInvoice => 'Purchase invoice',
            self::Payment => 'Supplier payment',
            self::CreditNote => 'Supplier credit note',
            self::SupplierReturn => 'Supplier return',
            self::DebitAdjustment => 'Debit adjustment',
            self::CreditAdjustment => 'Credit adjustment',
            self::Reversal => 'Reversal',
        };
    }

    /**
     * The direction an entry of this type must have (a reversal takes the
     * opposite of the entry it reverses, so it has none of its own).
     */
    public function direction(): ?LedgerDirection
    {
        return match ($this) {
            self::OpeningBalance, self::PurchaseInvoice, self::CreditAdjustment => LedgerDirection::Credit,
            self::Payment, self::CreditNote, self::SupplierReturn, self::DebitAdjustment => LedgerDirection::Debit,
            self::Reversal => null,
        };
    }

    /** Types that add to what is owed to the supplier are blocked while the account is suspended. */
    public function isNewLiability(): bool
    {
        return $this === self::PurchaseInvoice || $this === self::OpeningBalance || $this === self::CreditAdjustment;
    }
}
