<?php

namespace App\Modules\Suppliers\Http\Requests;

use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Enums\PaymentMethod;
use App\Modules\Suppliers\Enums\PaymentTermsType;
use App\Modules\Suppliers\Http\Rules\IsoCurrencyCode;
use Illuminate\Validation\Rule;

/**
 * Validation rules shared by the supplier requests (registration with initial
 * terms and bank account, and the dedicated terms / contact / bank endpoints).
 */
final class SupplierRules
{
    public const PHONE_REGEX = '/^(?=(?:\D*\d){5})[0-9+\-\s()]+$/';

    public const PHONE_MESSAGE = 'Use digits, spaces and + - ( ) only, with at least 5 digits.';

    /**
     * @return list<mixed>
     */
    public static function phone(): array
    {
        return ['nullable', 'string', 'max:30', 'regex:'.self::PHONE_REGEX];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function terms(string $prefix = ''): array
    {
        return [
            $prefix.'payment_terms_type' => ['required', Rule::enum(PaymentTermsType::class)],
            /** ISO 4217 code of the currency the supplier invoices in. */
            $prefix.'currency_code' => ['required', 'string', new IsoCurrencyCode],
            /** Credit terms only. */
            $prefix.'credit_period_days' => ['nullable', 'integer', 'min:0', 'max:365', 'required_if:'.$prefix.'payment_terms_type,'.PaymentTermsType::Credit->value],
            /** Credit terms only; decimal string, 0 = no limit set. */
            $prefix.'credit_limit' => ['nullable', 'string', 'regex:'.Amounts::REGEX],
            /** Default payment due period in days (any payment terms). */
            $prefix.'payment_due_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            $prefix.'default_payment_method' => ['nullable', Rule::enum(PaymentMethod::class)],
            $prefix.'payment_instructions' => ['nullable', 'string', 'max:1000'],
            $prefix.'payment_terms_notes' => ['nullable', 'string', 'max:1000'],
            $prefix.'delivery_terms' => ['nullable', 'string', 'max:1000'],
            $prefix.'general_conditions' => ['nullable', 'string', 'max:5000'],
            $prefix.'internal_remarks' => ['nullable', 'string', 'max:5000'],
            /** Defaults to today (organisation business date); cannot be in the past. */
            $prefix.'effective_from' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function bank(string $prefix = '', bool $requireNumber = true): array
    {
        return [
            $prefix.'account_name' => ['required', 'string', 'max:150'],
            $prefix.'bank_name' => ['required', 'string', 'max:150'],
            $prefix.'branch_name' => ['nullable', 'string', 'max:150'],
            $prefix.'account_number' => [$requireNumber ? 'required' : 'nullable', 'string', 'min:4', 'max:50', 'regex:/^[A-Za-z0-9\-\s]+$/'],
            $prefix.'swift_code' => ['nullable', 'string', 'regex:/^[A-Za-z]{4}[A-Za-z]{2}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?$/'],
            $prefix.'iban' => ['nullable', 'string', 'max:34', 'regex:/^[A-Za-z0-9\s]+$/'],
            $prefix.'currency_code' => ['nullable', 'string', new IsoCurrencyCode],
            $prefix.'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
