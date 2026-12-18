<?php

namespace App\Modules\SalesRepresentatives\Policies;

use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\SalesRepresentatives\SalesRepresentativePermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Permission check + organisation scope. Records of another organisation are
 * reported as not found (404) so their existence is not revealed.
 */
class SalesRepresentativePolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, SalesRepresentative $rep): Response
    {
        return $this->scoped($user, $rep, P::VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::CREATE);
    }

    public function update(OrganizationMember $user, SalesRepresentative $rep): Response
    {
        return $this->scoped($user, $rep, P::UPDATE);
    }

    public function approve(OrganizationMember $user, SalesRepresentative $rep): Response
    {
        return $this->scoped($user, $rep, P::APPROVE);
    }

    public function changeStatus(OrganizationMember $user, SalesRepresentative $rep): Response
    {
        return $this->scoped($user, $rep, P::CHANGE_STATUS);
    }

    private function scoped(OrganizationMember $user, SalesRepresentative $rep, string $permission): Response
    {
        if ($rep->organization_id !== $user->organizationId()) {
            return Response::denyAsNotFound();
        }

        return $user->can($permission) ? Response::allow() : Response::deny();
    }
}
