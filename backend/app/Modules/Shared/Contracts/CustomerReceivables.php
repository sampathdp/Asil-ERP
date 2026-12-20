<?php

namespace App\Modules\Shared\Contracts;

use Brick\Money\Money;

/**
 * Stage 2.8 (Accounts Receivable) implements this. Until then NoCustomerReceivables
 * is bound and returns null, which the sales credit check reports honestly as
 * "outstanding balance not verifiable".
 */
interface CustomerReceivables
{
    /** Outstanding receivable of the customer, or null when no receivable data exists. */
    public function outstanding(int $organizationId, int $customerId): ?Money;
}
