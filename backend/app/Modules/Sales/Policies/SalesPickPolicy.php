<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Sales\Models\SalesPick;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SalesPickPolicy extends ScopedSalesPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::PICKING_VIEW);
    }

    public function view(OrganizationMember $user, SalesPick $pick): Response
    {
        return $this->scoped($user, $pick, P::PICKING_VIEW);
    }

    public function confirm(OrganizationMember $user, SalesPick $pick): Response
    {
        return $this->scoped($user, $pick, P::PICKING_CONFIRM);
    }

    public function cancel(OrganizationMember $user, SalesPick $pick): Response
    {
        return $this->scoped($user, $pick, P::PICKING_CREATE);
    }
}
