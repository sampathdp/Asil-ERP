<?php

namespace App\Modules\Customers\Services;

use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Money\Money;

/**
 * The single place that decides whether a customer may take more credit.
 *
 * Future sales transactions MUST call assertCanExtendCredit() inside their
 * database transaction, after locking the customer row (lockForUpdate) and
 * computing the outstanding balance under that lock, so two concurrent sales
 * cannot both pass the check. There is deliberately no silent override: a
 * refusal is an exception the caller must handle.
 *
 * The credit period (overdue invoices) cannot be checked until invoices exist;
 * that rule will be added here in the sales phase.
 */
final class CustomerCreditPolicy
{
    /**
     * Remaining credit (never negative).
     */
    public function availableCredit(Customer $customer, Money $outstanding): Money
    {
        $available = $customer->credit_limit->minus($outstanding);

        return $available->isNegative() ? Money::zero($customer->currency_code, $available->getContext()) : $available;
    }

    /**
     * @throws BusinessRuleViolation CUSTOMER_NOT_ACTIVE | CREDIT_NOT_ALLOWED | CREDIT_LIMIT_EXCEEDED
     */
    public function assertCanExtendCredit(Customer $customer, Money $outstanding, Money $amount): void
    {
        if ($customer->status !== ApprovalStatus::Active) {
            throw new BusinessRuleViolation('Credit can only be given to approved, active customers.', 'CUSTOMER_NOT_ACTIVE');
        }

        if ($customer->credit_limit->isZero()) {
            throw new BusinessRuleViolation('This customer has no credit facility.', 'CREDIT_NOT_ALLOWED');
        }

        if ($outstanding->plus($amount)->isGreaterThan($customer->credit_limit)) {
            throw new BusinessRuleViolation(
                sprintf(
                    'This sale would exceed the customer\'s credit limit of %s (available: %s).',
                    $customer->credit_limit->getAmount(),
                    $this->availableCredit($customer, $outstanding)->getAmount(),
                ),
                'CREDIT_LIMIT_EXCEEDED',
            );
        }
    }
}
