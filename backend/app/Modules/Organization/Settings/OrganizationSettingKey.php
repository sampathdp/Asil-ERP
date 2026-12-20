<?php

namespace App\Modules\Organization\Settings;

/**
 * Registry of administrator-configurable business settings. Business values
 * that may change (credit days, validity periods, stock policy) belong here -
 * never hard-coded in actions. Add a case + its definition when a module needs
 * a new setting.
 */
enum OrganizationSettingKey: string
{
    case AllowNegativeStock = 'inventory.allow_negative_stock';
    case QuotationValidityDays = 'sales.quotation_validity_days';
    case DefaultCreditDays = 'finance.default_credit_days';
    case PurchasePriceToleranceBps = 'purchasing.price_tolerance_bps';
    case PurchaseQuantityToleranceBps = 'purchasing.quantity_tolerance_bps';
    case PurchaseOverReceiptBps = 'purchasing.over_receipt_bps';

    public function label(): string
    {
        return match ($this) {
            self::AllowNegativeStock => 'Allow stock to go below zero',
            self::QuotationValidityDays => 'Quotation validity (days)',
            self::DefaultCreditDays => 'Default customer credit period (days)',
            self::PurchasePriceToleranceBps => 'Invoice price tolerance (basis points, 100 = 1%)',
            self::PurchaseQuantityToleranceBps => 'Invoice quantity tolerance (basis points, 100 = 1%)',
            self::PurchaseOverReceiptBps => 'Over-receipt allowance on purchase orders (basis points, 100 = 1%)',
        };
    }

    /**
     * 'boolean' | 'integer' | 'string'
     */
    public function type(): string
    {
        return match ($this) {
            self::AllowNegativeStock => 'boolean',
            self::QuotationValidityDays, self::DefaultCreditDays,
            self::PurchasePriceToleranceBps, self::PurchaseQuantityToleranceBps, self::PurchaseOverReceiptBps => 'integer',
        };
    }

    public function default(): bool|int
    {
        return match ($this) {
            self::AllowNegativeStock => false,
            self::QuotationValidityDays => 14,
            self::DefaultCreditDays => 30,
            self::PurchasePriceToleranceBps, self::PurchaseQuantityToleranceBps, self::PurchaseOverReceiptBps => 0,
        };
    }

    /**
     * @return list<string>
     */
    public function rules(): array
    {
        return match ($this) {
            self::AllowNegativeStock => ['boolean'],
            self::QuotationValidityDays => ['integer', 'min:1', 'max:365'],
            self::DefaultCreditDays => ['integer', 'min:0', 'max:365'],
            self::PurchasePriceToleranceBps, self::PurchaseQuantityToleranceBps, self::PurchaseOverReceiptBps => ['integer', 'min:0', 'max:10000'],
        };
    }
}
