<?php

namespace App\Modules\Inventory\Enums;

/**
 * What kind of event a stock posting records. Later modules add their own
 * cases (purchase_receipt, sales_dispatch, customer_return, supplier_return).
 */
enum PostingType: string
{
    case OpeningStock = 'opening_stock';
    case Adjustment = 'adjustment';
    case TransferDispatch = 'transfer_dispatch';
    case TransferReceipt = 'transfer_receipt';
    case TransferLoss = 'transfer_loss';
    case Reversal = 'reversal';
    case PurchaseReceipt = 'purchase_receipt';
    case LandedCostAdjustment = 'landed_cost_adjustment';
    case SalesDispatch = 'sales_dispatch';
    case CustomerReturn = 'customer_return';

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Opening stock',
            self::Adjustment => 'Stock adjustment',
            self::TransferDispatch => 'Transfer dispatch',
            self::TransferReceipt => 'Transfer receipt',
            self::TransferLoss => 'Transfer shortage',
            self::Reversal => 'Reversal',
            self::PurchaseReceipt => 'Purchase receipt',
            self::LandedCostAdjustment => 'Landed cost adjustment',
            self::SalesDispatch => 'Sales dispatch',
            self::CustomerReturn => 'Customer return',
        };
    }
}
