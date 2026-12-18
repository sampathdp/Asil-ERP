<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which warehouses a user may see and post for (decision B9): every warehouse
 * of the organisation, or only those of the user's branch when the user is
 * bound to one.
 */
final class InventoryScope
{
    /**
     * Subquery of warehouse ids in the user's scope, for whereIn().
     *
     * @return Builder<Warehouse>
     */
    public static function warehouseIds(OrganizationMember $user): Builder
    {
        return Warehouse::query()
            ->select('id')
            ->where('organization_id', $user->organizationId())
            ->when($user->branchId() !== null, fn (Builder $query) => $query->where('branch_id', $user->branchId()));
    }

    public static function coversWarehouse(OrganizationMember $user, int $warehouseId): bool
    {
        return self::warehouseIds($user)->whereKey($warehouseId)->exists();
    }

    public static function isBranchRestricted(OrganizationMember $user): bool
    {
        return $user->branchId() !== null;
    }
}
