<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SalesDispatchPolicy extends ScopedSalesPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::DISPATCHES_VIEW);
    }

    public function view(OrganizationMember $user, SalesDispatch $dispatch): Response
    {
        return $this->scoped($user, $dispatch, P::DISPATCHES_VIEW);
    }

    public function update(OrganizationMember $user, SalesDispatch $dispatch): Response
    {
        return $this->scoped($user, $dispatch, P::DISPATCHES_CREATE);
    }

    public function post(OrganizationMember $user, SalesDispatch $dispatch): Response
    {
        return $this->scoped($user, $dispatch, P::DISPATCHES_POST);
    }

    public function reverse(OrganizationMember $user, SalesDispatch $dispatch): Response
    {
        return $this->scoped($user, $dispatch, P::DISPATCHES_REVERSE);
    }
}
