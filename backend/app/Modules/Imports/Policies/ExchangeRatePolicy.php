<?php

namespace App\Modules\Imports\Policies;

use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class ExchangeRatePolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::RATES_VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::RATES_MANAGE);
    }

    public function approve(OrganizationMember $user, ImportExchangeRate $rate): Response
    {
        if ($rate->organization_id !== $user->organizationId()) {
            return Response::denyAsNotFound();
        }

        return $user->can(P::RATES_APPROVE) ? Response::allow() : Response::deny();
    }
}
