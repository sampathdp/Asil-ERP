<?php

namespace App\Modules\Purchasing\Enums;

enum CreditNoteReason: string
{
    case PriceCorrection = 'price_correction';
    case QuantityCorrection = 'quantity_correction';
    case SupplierDiscount = 'supplier_discount';
    case InvoiceCorrection = 'invoice_correction';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
