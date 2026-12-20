<?php

namespace App\Modules\Shared\Support;

use App\Modules\Shared\Contracts\CustomerReceivables;
use Brick\Money\Money;

final class NoCustomerReceivables implements CustomerReceivables
{
    public function outstanding(int $organizationId, int $customerId): ?Money
    {
        return null;
    }
}
