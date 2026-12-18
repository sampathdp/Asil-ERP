<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Domain\StateMachine\InvalidStateTransition;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Customer approval and activation workflow (see ApprovalStatus). Each
 * operation names the state it starts from, so "activate" cannot skip approval.
 */
final class ChangeCustomerStatus
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function approve(Customer $customer, OrganizationMember $actor): Customer
    {
        return $this->transition($customer, ApprovalStatus::PendingApproval, ApprovalStatus::Active, 'customer.approved', null,
            function (Customer $customer) use ($actor): void {
                $customer->approved_by = (int) $actor->getAuthIdentifier();
                $customer->approved_at = now();
            });
    }

    public function reject(Customer $customer, string $reason): Customer
    {
        return $this->transition($customer, ApprovalStatus::PendingApproval, ApprovalStatus::Rejected, 'customer.rejected', $reason);
    }

    public function resubmit(Customer $customer): Customer
    {
        return $this->transition($customer, ApprovalStatus::Rejected, ApprovalStatus::PendingApproval, 'customer.resubmitted', null);
    }

    public function deactivate(Customer $customer, string $reason): Customer
    {
        return $this->transition($customer, ApprovalStatus::Active, ApprovalStatus::Inactive, 'customer.deactivated', $reason);
    }

    public function activate(Customer $customer): Customer
    {
        return $this->transition($customer, ApprovalStatus::Inactive, ApprovalStatus::Active, 'customer.activated', null);
    }

    /**
     * @param  (Closure(Customer): void)|null  $apply
     */
    private function transition(
        Customer $customer,
        ApprovalStatus $from,
        ApprovalStatus $to,
        string $event,
        ?string $reason,
        ?Closure $apply = null,
    ): Customer {
        return DB::transaction(function () use ($customer, $from, $to, $event, $reason, $apply): Customer {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

            if ($customer->status !== $from) {
                throw InvalidStateTransition::between($customer->status, $to);
            }
            $customer->status->assertCanTransitionTo($to);

            $customer->status = $to;
            $customer->status_reason = $reason;
            if ($apply !== null) {
                $apply($customer);
            }
            $customer->save();

            $this->audit->recordUpdate($event, 'customers', $customer, $reason === null ? [] : ['reason' => $reason]);

            return $customer;
        });
    }
}
