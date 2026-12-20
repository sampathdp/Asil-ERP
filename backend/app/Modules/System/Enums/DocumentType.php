<?php

namespace App\Modules\System\Enums;

/**
 * Document series that receive generated numbers. Each has a default prefix;
 * the actual format per organization lives in document_sequences.
 */
enum DocumentType: string
{
    case ShopReference = 'shop_reference';
    case SalesRepReference = 'sales_rep_reference';
    case Quotation = 'quotation';
    case SalesOrder = 'sales_order';
    case Invoice = 'invoice';
    case PaymentReceipt = 'payment_receipt';
    case ReturnNote = 'return_note';
    case Refund = 'refund';
    case Shipment = 'shipment';
    case ImportRecord = 'import_record';
    case OpeningStock = 'opening_stock';
    case StockAdjustment = 'stock_adjustment';
    case StockTransfer = 'stock_transfer';
    case StockReversal = 'stock_reversal';
    case SupplierReference = 'supplier_reference';
    case PurchaseOrder = 'purchase_order';
    case GoodsReceivedNote = 'goods_received_note';
    case SupplierInvoice = 'supplier_invoice';
    case SupplierPayment = 'supplier_payment';
    case SupplierCreditNote = 'supplier_credit_note';
    case ImportShipment = 'import_shipment';
    case LandedCostCalculation = 'landed_cost_calculation';
    case LandedCostAdjustment = 'landed_cost_adjustment';
    case SalesPick = 'sales_pick';
    case SalesDispatch = 'sales_dispatch';
    case CustomerReturn = 'customer_return';
    case CustomerCreditNote = 'customer_credit_note';
    case CustomerPayment = 'customer_payment';
    case CustomerAdjustment = 'customer_adjustment';

    public function label(): string
    {
        return match ($this) {
            self::ShopReference => 'Shop reference',
            self::SalesRepReference => 'Sales representative reference',
            self::Quotation => 'Quotation',
            self::SalesOrder => 'Sales order',
            self::Invoice => 'Invoice',
            self::PaymentReceipt => 'Payment receipt',
            self::ReturnNote => 'Return note',
            self::Refund => 'Refund',
            self::Shipment => 'Shipment',
            self::ImportRecord => 'Purchase / import record',
            self::OpeningStock => 'Opening stock posting',
            self::StockAdjustment => 'Stock adjustment',
            self::StockTransfer => 'Warehouse transfer',
            self::StockReversal => 'Stock reversal',
            self::SupplierReference => 'Supplier reference',
            self::PurchaseOrder => 'Purchase order',
            self::GoodsReceivedNote => 'Goods received note',
            self::SupplierInvoice => 'Supplier invoice (internal reference)',
            self::SupplierPayment => 'Supplier payment',
            self::SupplierCreditNote => 'Supplier credit note',
            self::ImportShipment => 'Import shipment',
            self::LandedCostCalculation => 'Landed cost calculation',
            self::LandedCostAdjustment => 'Landed cost adjustment',
            self::SalesPick => 'Picking list',
            self::SalesDispatch => 'Sales dispatch',
            self::CustomerReturn => 'Customer return',
            self::CustomerCreditNote => 'Customer credit note',
            self::CustomerPayment => 'Customer payment receipt',
            self::CustomerAdjustment => 'Customer account adjustment',
        };
    }

    /**
     * @return array{prefix: string, format: string, padding: int, reset_period: string}
     */
    public function defaults(): array
    {
        return match ($this) {
            self::ShopReference => ['prefix' => 'SHP', 'format' => '{PREFIX}-{SEQ}', 'padding' => 5, 'reset_period' => 'never'],
            self::SalesRepReference => ['prefix' => 'REP', 'format' => '{PREFIX}-{SEQ}', 'padding' => 3, 'reset_period' => 'never'],
            self::Quotation => ['prefix' => 'QT', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::SalesOrder => ['prefix' => 'SO', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::Invoice => ['prefix' => 'INV', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::PaymentReceipt => ['prefix' => 'RCP', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::ReturnNote => ['prefix' => 'RTN', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::Refund => ['prefix' => 'RFD', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::Shipment => ['prefix' => 'SHM', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::ImportRecord => ['prefix' => 'IMP', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::OpeningStock => ['prefix' => 'OPS', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::StockAdjustment => ['prefix' => 'ADJ', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::StockTransfer => ['prefix' => 'TRF', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::StockReversal => ['prefix' => 'REV', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::SupplierReference => ['prefix' => 'SUP', 'format' => '{PREFIX}-{SEQ}', 'padding' => 5, 'reset_period' => 'never'],
            self::PurchaseOrder => ['prefix' => 'PO', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::GoodsReceivedNote => ['prefix' => 'GRN', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::SupplierInvoice => ['prefix' => 'SPI', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::SupplierPayment => ['prefix' => 'SPY', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::SupplierCreditNote => ['prefix' => 'SCN', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::ImportShipment => ['prefix' => 'IMP', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::LandedCostCalculation => ['prefix' => 'LCC', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::LandedCostAdjustment => ['prefix' => 'LCA', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 5, 'reset_period' => 'yearly'],
            self::SalesPick => ['prefix' => 'PCK', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::SalesDispatch => ['prefix' => 'DSP', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::CustomerReturn => ['prefix' => 'RET', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::CustomerCreditNote => ['prefix' => 'CCN', 'format' => '{PREFIX}-{YYYY}-{SEQ}', 'padding' => 6, 'reset_period' => 'yearly'],
            self::CustomerPayment => ['prefix' => 'RCT', 'format' => '{PREFIX}-{SEQ}', 'padding' => 6, 'reset_period' => 'never'],
            self::CustomerAdjustment => ['prefix' => 'CADJ', 'format' => '{PREFIX}-{SEQ}', 'padding' => 6, 'reset_period' => 'never'],
        };
    }
}
