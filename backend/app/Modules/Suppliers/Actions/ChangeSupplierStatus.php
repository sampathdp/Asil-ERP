<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\StateMachine\InvalidStateTransition;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierAccounts;
use App\Modules\Suppliers\Services\SupplierStatusLog;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Supplier lifecycle (see SupplierStatus). Each operation names the state it
 * starts from, so "activate" cannot skip approval. Every change is written to
 * the status history and the audit log in the same transaction. Nothing here
 * touches purchase documents: deactivating a supplier stops NEW use only.
 */
final class ChangeSupplierStatus
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SupplierStatusLog $log,
        private readonly SupplierAccounts $accounts,
        private readonly SupplierTermsResolver $terms,
    ) {}

    public function submit(OrganizationMember $actor, Supplier $supplier): Supplier
    {
        return $this->transition($actor, $supplier, [SupplierStatus::Draft], SupplierStatus::PendingApproval, 'submitted', 'supplier.submitted', null,
            function (Supplier $supplier) use ($actor): void {
                $this->assertComplete($supplier);
                $supplier->submitted_at = now();
                $supplier->submitted_by = (int) $actor->getAuthIdentifier();
            });
    }

    public function resubmit(OrganizationMember $actor, Supplier $supplier): Supplier
    {
        return $this->transition($actor, $supplier, [SupplierStatus::Rejected], SupplierStatus::PendingApproval, 'resubmitted', 'supplier.resubmitted', null,
            function (Supplier $supplier) use ($actor): void {
                $this->assertComplete($supplier);
                $supplier->submitted_at = now();
                $supplier->submitted_by = (int) $actor->getAuthIdentifier();
            });
    }

    public function approve(OrganizationMember $actor, Supplier $supplier): Supplier
    {
        return $this->transition($actor, $supplier, [SupplierStatus::PendingApproval], SupplierStatus::Approved, 'approved', 'supplier.approved', null,
            function (Supplier $supplier) use ($actor): void {
                $supplier->approved_by = (int) $actor->getAuthIdentifier();
                $supplier->approved_at = now();

                $terms = $this->terms->current($supplier);
                if ($terms === null) {
                    throw $this->termsRequired();
                }
                $this->accounts->ensureFor($supplier, $terms->currency_code);
            });
    }

    public function reject(OrganizationMember $actor, Supplier $supplier, string $reason): Supplier
    {
        return $this->transition($actor, $supplier, [SupplierStatus::PendingApproval], SupplierStatus::Rejected, 'rejected', 'supplier.rejected', $reason);
    }

    public function activate(OrganizationMember $actor, Supplier $supplier): Supplier
    {
        return $this->transition($actor, $supplier, [SupplierStatus::Approved, SupplierStatus::Inactive], SupplierStatus::Active, 'activated', 'supplier.activated', null);
    }

    public function deactivate(OrganizationMember $actor, Supplier $supplier, string $reason): Supplier
    {
        return $this->transition($actor, $supplier, [SupplierStatus::Active], SupplierStatus::Inactive, 'deactivated', 'supplier.deactivated', $reason);
    }

    /**
     * @param  list<SupplierStatus>  $from
     * @param  (Closure(Supplier): void)|null  $apply  runs after the status is set, before saving
     */
    private function transition(
        OrganizationMember $actor,
        Supplier $supplier,
        array $from,
        SupplierStatus $to,
        string $action,
        string $event,
        ?string $reason,
        ?Closure $apply = null,
    ): Supplier {
        return DB::transaction(function () use ($actor, $supplier, $from, $to, $action, $event, $reason, $apply): Supplier {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            if (! in_array($supplier->status, $from, true)) {
                throw InvalidStateTransition::between($supplier->status, $to);
            }
            $supplier->status->assertCanTransitionTo($to);

            $previous = $supplier->status;
            $supplier->status = $to;
            $supplier->status_reason = $reason;
            if ($apply !== null) {
                $apply($supplier);
            }
            $supplier->save();
            // The account follows the saved status (it reads the supplier's new state).
            if (in_array($to, [SupplierStatus::Active, SupplierStatus::Inactive], true)) {
                $this->accounts->syncStatus($supplier);
            }

            $this->log->record($supplier, $action, $previous, $to, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->record($event, 'suppliers', $supplier,
                ['status' => $previous->value], ['status' => $to->value],
                $reason === null ? [] : ['reason' => $reason],
            );

            return $supplier->refresh();
        });
    }

    /**
     * Minimum for review: a usable address and way to reach the supplier, and terms.
     *
     * @throws BusinessRuleViolation
     */
    private function assertComplete(Supplier $supplier): void
    {
        $errors = [];

        if ($supplier->address_line1 === null) {
            $errors['address_line1'] = ['Enter the business address before submitting.'];
        }
        $hasContact = $supplier->email !== null || $supplier->phone !== null
            || $supplier->contacts()->where('is_active', true)->exists();
        if (! $hasContact) {
            $errors['email'] = ['Enter an email or telephone number, or add a contact, before submitting.'];
        }
        if ($this->terms->current($supplier) === null) {
            $errors['terms'] = ['Set the commercial terms (payment terms and currency) before submitting.'];
        }

        if ($errors !== []) {
            throw new BusinessRuleViolation('The supplier is not complete enough to submit for approval.', 'SUPPLIER_INCOMPLETE', $errors);
        }
    }

    private function termsRequired(): BusinessRuleViolation
    {
        return new BusinessRuleViolation('The supplier has no commercial terms.', 'SUPPLIER_TERMS_REQUIRED', ['terms' => ['Set the commercial terms first.']]);
    }
}
