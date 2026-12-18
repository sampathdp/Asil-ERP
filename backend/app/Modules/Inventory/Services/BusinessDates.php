<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Carbon;

/**
 * Business dates in the organisation's time zone (ADR-010). Stock transaction
 * dates may be in the past but not in the future (decision B13).
 */
final class BusinessDates
{
    public static function today(int $organizationId): string
    {
        $timezone = (string) Organization::query()->whereKey($organizationId)->value('timezone');

        return Carbon::now($timezone)->toDateString();
    }

    public static function assertNotFuture(int $organizationId, string $date, string $field = 'transaction_date'): void
    {
        if ($date > self::today($organizationId)) {
            throw new BusinessRuleViolation('The transaction date cannot be in the future.', 'TRANSACTION_DATE_IN_FUTURE', [
                $field => ['The transaction date cannot be in the future.'],
            ]);
        }
    }
}
