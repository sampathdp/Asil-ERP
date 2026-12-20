<?php

namespace App\Modules\Imports\Policies;

use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class LandedCostPolicy
{
    use ScopesToWarehouses;

    public function view(OrganizationMember $user, ImportLandedCostCalculation $calculation): Response
    {
        return $this->check($user, $calculation, P::LANDED_VIEW);
    }

    public function update(OrganizationMember $user, ImportLandedCostCalculation $calculation): Response
    {
        return $this->check($user, $calculation, P::LANDED_CREATE);
    }

    public function submit(OrganizationMember $user, ImportLandedCostCalculation $calculation): Response
    {
        return $this->check($user, $calculation, P::LANDED_SUBMIT);
    }

    public function approve(OrganizationMember $user, ImportLandedCostCalculation $calculation): Response
    {
        return $this->check($user, $calculation, P::LANDED_APPROVE);
    }

    public function post(OrganizationMember $user, ImportLandedCostCalculation $calculation): Response
    {
        return $this->check($user, $calculation, P::LANDED_POST);
    }

    public function reverse(OrganizationMember $user, ImportLandedCostCalculation $calculation): Response
    {
        return $this->check($user, $calculation, P::LANDED_REVERSE);
    }

    private function check(OrganizationMember $user, ImportLandedCostCalculation $calculation, string $permission): Response
    {
        return $this->inScope($user, $calculation->organization_id, [$calculation->shipment->destination_warehouse_id], $permission);
    }
}
