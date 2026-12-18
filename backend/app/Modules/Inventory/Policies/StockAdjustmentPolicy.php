<?php

namespace App\Modules\Inventory\Policies;

use App\Modules\Inventory\InventoryPermissions as P;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class StockAdjustmentPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::ADJUSTMENTS_VIEW);
    }

    public function view(OrganizationMember $user, StockAdjustment $adjustment): Response
    {
        return $this->inScope($user, $adjustment->organization_id, [$adjustment->warehouse_id], P::ADJUSTMENTS_VIEW);
    }

    public function prepare(OrganizationMember $user, StockAdjustment $adjustment): Response
    {
        return $this->inScope($user, $adjustment->organization_id, [$adjustment->warehouse_id], P::ADJUSTMENTS_CREATE);
    }

    public function approve(OrganizationMember $user, StockAdjustment $adjustment): Response
    {
        return $this->inScope($user, $adjustment->organization_id, [$adjustment->warehouse_id], P::ADJUSTMENTS_APPROVE);
    }

    public function reverse(OrganizationMember $user, StockAdjustment $adjustment): Response
    {
        return $this->inScope($user, $adjustment->organization_id, [$adjustment->warehouse_id], P::REVERSE);
    }
}
