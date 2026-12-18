<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerRepresentativeAssignment;
use App\Modules\Customers\Services\AssignableRepresentatives;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Moves a customer to another sales representative (or removes the
 * assignment). Needs customers.reassign and a reason; writes the assignment
 * history row and the audit record in the same transaction.
 */
final class ReassignCustomer
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AssignableRepresentatives $representatives,
    ) {}

    public function handle(OrganizationMember $actor, Customer $customer, ?string $salesRepUlid, string $reason): Customer
    {
        return DB::transaction(function () use ($actor, $customer, $salesRepUlid, $reason): Customer {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $rep = $this->representatives->resolve($customer->organization_id, $salesRepUlid);
            $fromId = $customer->sales_representative_id;

            if ($fromId === $rep?->id) {
                throw new BusinessRuleViolation(
                    'The customer is already assigned to this sales representative.',
                    'ASSIGNMENT_UNCHANGED',
                    ['sales_representative_id' => ['Choose a different sales representative.']],
                );
            }

            $customer->sales_representative_id = $rep?->id;
            $customer->save();

            CustomerRepresentativeAssignment::query()->create([
                'customer_id' => $customer->id,
                'from_sales_representative_id' => $fromId,
                'to_sales_representative_id' => $rep?->id,
                'reason' => $reason,
                'assigned_by' => (int) $actor->getAuthIdentifier(),
            ]);

            $fromCode = $fromId === null ? null : SalesRepresentative::query()->whereKey($fromId)->value('code');
            $this->audit->record('customer.reassigned', 'customers', $customer,
                ['sales_representative' => $fromCode],
                ['sales_representative' => $rep?->code],
                ['reason' => $reason],
            );

            return $customer;
        });
    }
}
