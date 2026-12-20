<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Financial documents (invoices, payments, credit notes) are organisation
 * wide: another organisation's record is "not found", otherwise the
 * permission decides.
 */
abstract class OrganizationDocumentPolicy
{
    protected function allow(OrganizationMember $user, int $organizationId, string $permission): Response
    {
        if ($organizationId !== $user->organizationId()) {
            return Response::denyAsNotFound();
        }

        return $user->can($permission) ? Response::allow() : Response::deny();
    }
}
