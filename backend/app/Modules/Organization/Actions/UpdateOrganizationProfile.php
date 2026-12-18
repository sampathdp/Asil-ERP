<?php

namespace App\Modules\Organization\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Updates the company profile. base_currency and timezone are intentionally not
 * editable here: changing them after transactions exist would re-interpret
 * historical amounts and document periods, and needs a controlled migration.
 */
final class UpdateOrganizationProfile
{
    public const EDITABLE = [
        'name', 'legal_name', 'registration_number', 'tax_identification_number',
        'email', 'phone', 'address_line1', 'address_line2', 'city',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Organization $organization, array $attributes): Organization
    {
        return DB::transaction(function () use ($organization, $attributes): Organization {
            $organization->fill(array_intersect_key($attributes, array_flip(self::EDITABLE)))->save();
            $this->audit->recordUpdate('organization.updated', 'organization', $organization);

            return $organization;
        });
    }
}
