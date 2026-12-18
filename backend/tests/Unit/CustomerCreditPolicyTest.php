<?php

namespace Tests\Unit;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Services\CustomerCreditPolicy;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use Brick\Money\Money;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CustomerCreditPolicyTest extends TestCase
{
    private function customer(string $limit, ApprovalStatus $status = ApprovalStatus::Active): Customer
    {
        $customer = new Customer;
        $customer->setRawAttributes(['credit_limit' => $limit, 'currency_code' => 'LKR', 'status' => $status->value]);

        return $customer;
    }

    private function lkr(string $amount): Money
    {
        return Amounts::parse($amount, 'LKR');
    }

    private function code(callable $call): ?string
    {
        try {
            $call();
        } catch (BusinessRuleViolation $e) {
            return $e->errorCode;
        }

        return null;
    }

    #[Test]
    public function credit_within_the_limit_is_allowed_exactly_up_to_the_limit(): void
    {
        $policy = new CustomerCreditPolicy;
        $customer = $this->customer('100000.0000');

        $this->assertNull($this->code(fn () => $policy->assertCanExtendCredit($customer, $this->lkr('60000'), $this->lkr('40000'))));
        $this->assertSame('CREDIT_LIMIT_EXCEEDED', $this->code(fn () => $policy->assertCanExtendCredit($customer, $this->lkr('60000'), $this->lkr('40000.0001'))));
        $this->assertSame('40000.0000', (string) $policy->availableCredit($customer, $this->lkr('60000'))->getAmount());
        $this->assertSame('0.0000', (string) $policy->availableCredit($customer, $this->lkr('150000'))->getAmount());
    }

    #[Test]
    public function customers_without_credit_or_not_active_are_refused(): void
    {
        $policy = new CustomerCreditPolicy;

        $this->assertSame('CREDIT_NOT_ALLOWED', $this->code(fn () => $policy->assertCanExtendCredit($this->customer('0'), $this->lkr('0'), $this->lkr('1'))));
        $this->assertSame('CUSTOMER_NOT_ACTIVE', $this->code(fn () => $policy->assertCanExtendCredit(
            $this->customer('5000', ApprovalStatus::PendingApproval), $this->lkr('0'), $this->lkr('1'),
        )));
        $this->assertSame('CUSTOMER_NOT_ACTIVE', $this->code(fn () => $policy->assertCanExtendCredit(
            $this->customer('5000', ApprovalStatus::Inactive), $this->lkr('0'), $this->lkr('1'),
        )));
    }
}
