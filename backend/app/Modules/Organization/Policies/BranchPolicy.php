<?php

namespace App\Modules\Organization\Policies;

use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\OrganizationPermissions;
use App\Modules\Shared\Contracts\OrganizationMember;

/**
 * Permission check + record scope: a user only ever sees branches of their own
 * organization.
 */
class BranchPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(OrganizationPermissions::BRANCHES_VIEW);
    }

    public function view(OrganizationMember $user, Branch $branch): bool
    {
        return $branch->organization_id === $user->organizationId()
            && $user->can(OrganizationPermissions::BRANCHES_VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(OrganizationPermissions::BRANCHES_CREATE);
    }

    public function update(OrganizationMember $user, Branch $branch): bool
    {
        return $branch->organization_id === $user->organizationId()
            && $user->can(OrganizationPermissions::BRANCHES_UPDATE);
    }
}
