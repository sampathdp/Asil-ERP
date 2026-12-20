<?php

namespace App\Modules\Imports\Enums;

/**
 * What an exchange rate is for. A shipment or cost must name the rate it uses;
 * rates of different purposes are kept apart and never overwrite each other.
 */
enum RateType: string
{
    case PurchaseOrder = 'purchase_order';
    case SupplierInvoice = 'supplier_invoice';
    case Customs = 'customs';
    case Freight = 'freight';
    case Payment = 'payment';
    case General = 'general';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
