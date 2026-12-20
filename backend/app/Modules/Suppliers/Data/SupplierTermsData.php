<?php

namespace App\Modules\Suppliers\Data;

use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Enums\PaymentMethod;
use App\Modules\Suppliers\Enums\PaymentTermsType;
use Brick\Money\Money;

/**
 * Validated commercial terms input.
 */
final readonly class SupplierTermsData
{
    public function __construct(
        public PaymentTermsType $paymentTermsType,
        public string $currencyCode,
        public ?int $creditPeriodDays,
        public ?Money $creditLimit,
        public ?int $paymentDueDays,
        public ?PaymentMethod $defaultPaymentMethod,
        public ?string $paymentInstructions,
        public ?string $paymentTermsNotes,
        public ?string $deliveryTerms,
        public ?string $generalConditions,
        public ?string $internalRemarks,
        public ?string $effectiveFrom,
    ) {}

    /**
     * @param  array<string, mixed>  $v
     */
    public static function fromValidated(array $v): self
    {
        $text = static fn (string $key): ?string => isset($v[$key]) && is_string($v[$key]) && trim($v[$key]) !== '' ? trim($v[$key]) : null;
        $currency = strtoupper((string) $v['currency_code']);
        $type = PaymentTermsType::from((string) $v['payment_terms_type']);

        return new self(
            $type,
            $currency,
            $type->isCredit() && isset($v['credit_period_days']) ? (int) $v['credit_period_days'] : null,
            $type->isCredit() && isset($v['credit_limit']) && $v['credit_limit'] !== '' ? Amounts::parse((string) $v['credit_limit'], $currency) : null,
            isset($v['payment_due_days']) && $v['payment_due_days'] !== '' ? (int) $v['payment_due_days'] : null,
            isset($v['default_payment_method']) && $v['default_payment_method'] !== '' ? PaymentMethod::from((string) $v['default_payment_method']) : null,
            $text('payment_instructions'),
            $text('payment_terms_notes'),
            $text('delivery_terms'),
            $text('general_conditions'),
            $text('internal_remarks'),
            $text('effective_from'),
        );
    }
}
