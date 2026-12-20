<?php

namespace App\Modules\Inventory\Enums;

/**
 * One line of the stock ledger. Each type has a fixed direction and says
 * whether it changes a warehouse balance and/or the product's cost pool.
 *
 * purchase_receipt, sales_dispatch, customer_return and supplier_return are
 * declared so that the purchasing, sales and returns modules can post through
 * the same ledger; nothing in Stage 2.1 creates them.
 */
enum MovementType: string
{
    case OpeningStock = 'opening_stock';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TransferLoss = 'transfer_loss';
    case ReversalIn = 'reversal_in';
    case ReversalOut = 'reversal_out';
    case PurchaseReceipt = 'purchase_receipt';
    case SalesDispatch = 'sales_dispatch';
    case CustomerReturn = 'customer_return';
    case SupplierReturn = 'supplier_return';
    case LandedCostIn = 'landed_cost_in';
    case LandedCostOut = 'landed_cost_out';

    public function isInbound(): bool
    {
        return match ($this) {
            self::OpeningStock, self::AdjustmentIn, self::TransferIn, self::ReversalIn,
            self::PurchaseReceipt, self::CustomerReturn => true,
            default => false,
        };
    }

    /**
     * Value-only movements (landed cost, ADR-048) move no quantity: they add
     * value to, or remove value from, the product's cost pool.
     */
    public function isValueOnly(): bool
    {
        return $this === self::LandedCostIn || $this === self::LandedCostOut;
    }

    /**
     * Whether the movement changes a warehouse/location balance. A transfer
     * shortage leaves the in-transit quantity, which is not in any warehouse.
     */
    public function affectsBalance(): bool
    {
        return $this !== self::TransferLoss && ! $this->isValueOnly();
    }

    /**
     * Whether the movement changes the product's organisation-wide cost pool.
     * Stock moving between warehouses stays in the pool (decision B1).
     */
    public function affectsCostPool(): bool
    {
        return ! in_array($this, [self::TransferOut, self::TransferIn], true);
    }

    /**
     * Inbound movements that need active master data (decision B16).
     * Reversals restore what was there; transfer receipts may complete for a
     * product deactivated while it was in transit.
     */
    public function requiresActiveProduct(): bool
    {
        return in_array($this, [self::OpeningStock, self::AdjustmentIn, self::PurchaseReceipt, self::CustomerReturn], true);
    }

    public function requiresActiveWarehouse(): bool
    {
        return $this->isInbound() && $this !== self::ReversalIn;
    }

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Opening stock',
            self::AdjustmentIn => 'Adjustment (increase)',
            self::AdjustmentOut => 'Adjustment (decrease)',
            self::TransferOut => 'Transfer out',
            self::TransferIn => 'Transfer in',
            self::TransferLoss => 'Transfer shortage',
            self::ReversalIn => 'Reversal (in)',
            self::ReversalOut => 'Reversal (out)',
            self::PurchaseReceipt => 'Purchase receipt',
            self::SalesDispatch => 'Sales dispatch',
            self::CustomerReturn => 'Customer return',
            self::SupplierReturn => 'Supplier return',
            self::LandedCostIn => 'Landed cost (value added)',
            self::LandedCostOut => 'Landed cost (value removed)',
        };
    }
}
