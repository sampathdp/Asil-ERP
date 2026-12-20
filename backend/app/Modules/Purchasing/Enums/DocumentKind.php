<?php

namespace App\Modules\Purchasing\Enums;

/** Types of purchasing document recorded in purchasing_status_history. */
enum DocumentKind: string
{
    case PurchaseOrder = 'purchase_order';
    case GoodsReceivedNote = 'goods_received_note';
    case SupplierInvoice = 'supplier_invoice';
    case SupplierPayment = 'supplier_payment';
    case SupplierCreditNote = 'supplier_credit_note';
}
