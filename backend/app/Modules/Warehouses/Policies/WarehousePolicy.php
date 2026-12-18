<?php

namespace App\Modules\Warehouses\Policies;

use App\Modules\Shared\Authorization\ScopesToOrganization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\WarehousePermissions as P;
use Illuminate\Auth\Access\Response;

class WarehousePolicy
{
    use ScopesToOrganization;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, Warehouse $warehouse): Response
    {
        return $this->scoped($user, $warehouse, P::VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::CREATE);
    }

    public function update(OrganizationMember $user, Warehouse $warehouse): Response
    {
        return $this->scoped($user, $warehouse, P::UPDATE);
    }

    public function changeStatus(OrganizationMember $user, Warehouse $warehouse): Response
    {
        return $this->scoped($user, $warehouse, P::CHANGE_STATUS);
    }

    public function manageLocations(OrganizationMember $user, Warehouse $warehouse): Response
    {
        return $this->scoped($user, $warehouse, P::MANAGE_LOCATIONS);
    }

    public function prepareOpeningStock(OrganizationMember $user, Warehouse $warehouse): Response
    {
        return $this->scoped($user, $warehouse, P::PREPARE_OPENING_STOCK);
    }
}
