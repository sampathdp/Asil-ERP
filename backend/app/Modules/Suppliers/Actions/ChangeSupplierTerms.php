<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Data\SupplierTermsData;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierTerms;
use App\Modules\Suppliers\Services\SupplierAccounts;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use Illuminate\Support\Facades\DB;

/**
 * Appends a new version of a supplier's commercial terms (ADR-025 style).
 * Versions are never edited; the one in force is resolved by date. Documents
 * that already used an earlier version keep pointing at it.
 */
final class ChangeSupplierTerms
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SupplierTermsResolver $resolver,
        private readonly SupplierAccounts $accounts,
    ) {}

    public function handle(OrganizationMember $actor, Supplier $supplier, SupplierTermsData $data, ?string $reason): SupplierTerms
    {
        return DB::transaction(function () use ($actor, $supplier, $data, $reason): SupplierTerms {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if ($supplier->status === SupplierStatus::PendingApproval) {
                throw new BusinessRuleViolation('The supplier is under review; terms cannot change until it is approved or rejected.', 'SUPPLIER_LOCKED_FOR_REVIEW');
            }
            if ($supplier->status->isApproved() && ($reason === null || strlen($reason) < 3)) {
                throw new BusinessRuleViolation(
                    'A reason is required to change the terms of an approved supplier.',
                    'REASON_REQUIRED',
                    ['reason' => ['Enter the reason for this change.']],
                );
            }

            $today = $this->resolver->businessDate($supplier->organization_id);
            $effectiveFrom = $data->effectiveFrom ?? $today;
            if ($effectiveFrom < $today) {
                throw new BusinessRuleViolation(
                    'Terms cannot start in the past: documents created since then already used the earlier terms.',
                    'TERMS_BACKDATED',
                    ['effective_from' => ["Use {$today} or a later date."]],
                );
            }

            $previous = $this->resolver->current($supplier);
            if ($supplier->status->isApproved()) {
                $this->accounts->changeCurrency($supplier, $data->currencyCode);
            }

            $terms = new SupplierTerms([
                'supplier_id' => $supplier->id,
                'effective_from' => $effectiveFrom,
                'payment_terms_type' => $data->paymentTermsType,
                'credit_period_days' => $data->creditPeriodDays,
                'credit_limit' => $data->creditLimit,
                'payment_due_days' => $data->paymentDueDays,
                'currency_code' => $data->currencyCode,
                'default_payment_method' => $data->defaultPaymentMethod,
                'payment_instructions' => $data->paymentInstructions,
                'payment_terms_notes' => $data->paymentTermsNotes,
                'delivery_terms' => $data->deliveryTerms,
                'general_conditions' => $data->generalConditions,
                'internal_remarks' => $data->internalRemarks,
                'change_reason' => $reason,
                'created_by' => (int) $actor->getAuthIdentifier(),
            ]);
            $terms->save();

            $this->audit->record('supplier_terms.changed', 'suppliers', $supplier, $previous === null ? [] : $this->summary($previous), $this->summary($terms), [
                'terms' => $terms->ulid,
                'effective_from' => $effectiveFrom,
                'reason' => $reason,
            ]);

            return $terms;
        });
    }

    /**
     * Audit-safe summary (no free-text remarks).
     *
     * @return array<string, mixed>
     */
    private function summary(SupplierTerms $terms): array
    {
        return [
            'payment_terms_type' => $terms->payment_terms_type,
            'credit_period_days' => $terms->credit_period_days,
            'credit_limit' => Amounts::toJson($terms->credit_limit),
            'payment_due_days' => $terms->payment_due_days,
            'currency_code' => $terms->currency_code,
            'default_payment_method' => $terms->default_payment_method,
            'effective_from' => $terms->effective_from->toDateString(),
        ];
    }
}
