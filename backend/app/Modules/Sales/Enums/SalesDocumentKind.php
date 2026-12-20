<?php

namespace App\Modules\Sales\Enums;

enum SalesDocumentKind: string
{
    case Quotation = 'quotation';
    case SalesOrder = 'sales_order';
    case Pick = 'pick';
    case Dispatch = 'dispatch';
    case Invoice = 'invoice';
    case CustomerReturn = 'customer_return';
    case CreditNote = 'customer_credit_note';
}
