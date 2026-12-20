<?php

namespace App\Modules\Purchasing\Http\Controllers\Concerns;

use App\Modules\Inventory\Http\Controllers\ResolvesInventoryRecords;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Reuses the inventory record resolvers (warehouse scope, product filters,
 * enum and date validation) and adds supplier filters.
 */
trait ResolvesPurchasingRecords
{
    use ResolvesInventoryRecords;

    protected function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }

    protected function supplierFilter(string $column = 'supplier_id'): \Closure
    {
        return fn (Builder $query, string $ulid) => $query->whereIn($column, Supplier::query()->select('id')->where('ulid', $ulid));
    }
}
