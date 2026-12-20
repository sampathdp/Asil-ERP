<?php

namespace App\Modules\Sales\Services;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerCreditPolicy;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Shared\Contracts\CustomerReceivables;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Money\Money;

/**
 * Credit control for sales orders (ADR-054). Enforced today: customer active,
 * credit facility exists, order total within the credit limit. NOT enforceable
 * until Stage 2.8 supplies receivables: outstanding balance, overdue balance
 * and credit period. The result says which one applied ('verified' only when
 * receivables data exists, otherwise 'limit_only').
 */
final class SalesCreditCheck
{
    public function __construct(
        private readonly CustomerCreditPolicy $policy,
        private readonly CustomerReceivables $receivables,
    ) {}

    /**
     * Must run inside the transaction, after locking the customer row.
     *
     * @return string credit_check value: not_required | limit_only | verified | override
     *
     * @throws BusinessRuleViolation
     */
    public function evaluate(SalesOrder $order, Customer $customer, ?string $overrideReason, bool $mayOverride, Money $additional): string
    {
        if ($customer->status !== ApprovalStatus::Active) {
            throw new BusinessRuleViolation('Orders can only be placed for approved, active customers.', 'CUSTOMER_NOT_ACTIVE');
        }
        if ($order->payment_terms !== PaymentTerms::Credit) {
            return 'not_required';
        }

        $outstanding = $this->receivables->outstanding($order->organization_id, $customer->id);
        try {
            $this->policy->assertCanExtendCredit($customer, $outstanding ?? Money::zero($customer->currency_code, $customer->credit_limit->getContext()), $additional);
        } catch (BusinessRuleViolation $e) {
            if ($overrideReason !== null && $overrideReason !== '' && $mayOverride) {
                return 'override';
            }
            throw $e;
        }

        return $outstanding === null ? 'limit_only' : 'verified';
    }
}
