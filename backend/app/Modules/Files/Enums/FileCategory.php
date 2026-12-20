<?php

namespace App\Modules\Files\Enums;

/**
 * What a stored file is. The category decides whether it is sensitive (needs
 * files.view_sensitive to download). Business modules add categories as they
 * need them; sensitive is the safe default for anything personal or financial.
 */
enum FileCategory: string
{
    case General = 'general';
    case IdentityDocument = 'identity_document';
    case BusinessRegistration = 'business_registration';
    case PaymentSlip = 'payment_slip';
    case FinancialDocument = 'financial_document';
    case SupplierDocument = 'supplier_document';
    case ImportDocument = 'import_document';

    public function isSensitive(): bool
    {
        return $this !== self::General;
    }

    public function label(): string
    {
        return match ($this) {
            self::General => 'General document',
            self::IdentityDocument => 'NIC / identity document',
            self::BusinessRegistration => 'Business registration (BR)',
            self::PaymentSlip => 'Payment slip',
            self::FinancialDocument => 'Financial document',
            self::SupplierDocument => 'Supplier document',
            self::ImportDocument => 'Import document',
        };
    }
}
