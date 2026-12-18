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
        };
    }
}
