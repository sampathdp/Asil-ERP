<?php

namespace App\Modules\Inventory\Policies;

use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * A record of another organisation, or of warehouses outside the user's
 * branch, is reported as not found (404); otherwise the permission decides.
 */
trait ScopesToWarehouses
{
    /**
     * @param  list<int>  $warehouseIds  the record is visible when any of them is in scope
     */
    protected function inScope(OrganizationMember $user, int $organizationId, array $warehouseIds, string $permission): Response
    {
        if ($organizationId !== $user->organizationId()) {
            return Response::denyAsNotFound();
        }

        foreach ($warehouseIds as $warehouseId) {
            if (InventoryScope::coversWarehouse($user, $warehouseId)) {
                return $user->can($permission) ? Response::allow() : Response::deny();
            }
        }

        return Response::denyAsNotFound();
    }
}
