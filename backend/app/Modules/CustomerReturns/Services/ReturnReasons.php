<?php

namespace App\Modules\CustomerReturns\Services;

use App\Modules\CustomerReturns\Models\CustomerReturnReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Return reasons are editable per organisation; a starter set is created the first time one is needed. */
final class ReturnReasons
{
    private const DEFAULTS = [
        'WRONG_ITEM' => 'Wrong item supplied',
        'DEFECTIVE' => 'Defective on arrival',
        'DAMAGED_TRANSIT' => 'Damaged in transit',
        'NOT_NEEDED' => 'Customer no longer needs it',
        'WRONG_FITMENT' => 'Does not fit the vehicle',
        'WARRANTY' => 'Warranty claim',
        'OTHER' => 'Other',
    ];

    public function ensureDefaults(int $organizationId): void
    {
        if (CustomerReturnReason::query()->where('organization_id', $organizationId)->exists()) {
            return;
        }
        foreach (self::DEFAULTS as $code => $name) {
            DB::table('customer_return_reasons')->insertOrIgnore([
                'ulid' => (string) Str::ulid(),
                'organization_id' => $organizationId,
                'code' => $code,
                'name' => $name,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
