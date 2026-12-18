<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Support\Facades\DB;

/**
 * Changes a customer's credit limit and/or credit period. Needs
 * customers.manage_credit and a reason; old and new values are audited.
 */
final class ChangeCustomerCreditTerms
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Customer $customer, string $creditLimit, int $creditPeriodDays, string $reason): Customer
    {
        return DB::transaction(function () use ($customer, $creditLimit, $creditPeriodDays, $reason): Customer {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);

            $customer->credit_limit = Amounts::parse($creditLimit, $customer->currency_code);
            $customer->credit_period_days = $creditPeriodDays;

            if (! $customer->isDirty(['credit_limit', 'credit_period_days'])) {
                throw new BusinessRuleViolation('The credit terms are unchanged.', 'CREDIT_TERMS_UNCHANGED');
            }

            $customer->save();
            $this->audit->recordUpdate('customer.credit_terms_changed', 'customers', $customer, ['reason' => $reason]);

            return $customer;
        });
    }
}
