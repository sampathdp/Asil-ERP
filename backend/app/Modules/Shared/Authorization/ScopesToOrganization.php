<?php

namespace App\Modules\Shared\Authorization;

use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Policy helper: a record of another organisation is reported as not found
 * (404, its existence is not revealed); otherwise the permission decides.
 */
trait ScopesToOrganization
{
    protected function scoped(OrganizationMember $user, Model $record, string $permission): Response
    {
        if ((int) $record->getAttribute('organization_id') !== $user->organizationId()) {
            return Response::denyAsNotFound();
        }

        return $user->can($permission) ? Response::allow() : Response::deny();
    }
}
