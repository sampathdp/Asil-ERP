<?php

namespace App\Modules\Customers\Services;

use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use Illuminate\Validation\ValidationException;

/**
 * Customers can only be assigned to approved, active representatives of the
 * same organisation. The row is share-locked so the representative cannot be
 * deactivated while the assignment commits.
 */
final class AssignableRepresentatives
{
    public function resolve(int $organizationId, ?string $repUlid): ?SalesRepresentative
    {
        if ($repUlid === null || $repUlid === '') {
            return null;
        }

        $rep = SalesRepresentative::query()
            ->where('ulid', $repUlid)
            ->where('organization_id', $organizationId)
            ->sharedLock()
            ->first();

        if ($rep === null) {
            throw ValidationException::withMessages(['sales_representative_id' => 'The selected sales representative does not exist.']);
        }

        if ($rep->status !== ApprovalStatus::Active) {
            throw ValidationException::withMessages(['sales_representative_id' => 'Only active sales representatives can be assigned.']);
        }

        return $rep;
    }
}
