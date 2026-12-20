<?php

namespace App\Modules\Suppliers\Enums;

enum SupplierDocumentType: string
{
    case BusinessRegistration = 'business_registration';
    case TaxRegistration = 'tax_registration';
    case Agreement = 'agreement';
    case BankConfirmation = 'bank_confirmation';
    case ProductCatalogue = 'product_catalogue';
    case PriceList = 'price_list';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::BusinessRegistration => 'Business registration certificate',
            self::TaxRegistration => 'Tax registration document',
            self::Agreement => 'Supplier agreement',
            self::BankConfirmation => 'Bank account confirmation',
            self::ProductCatalogue => 'Product catalogue',
            self::PriceList => 'Price list',
            self::Other => 'Other supporting document',
        };
    }
}
