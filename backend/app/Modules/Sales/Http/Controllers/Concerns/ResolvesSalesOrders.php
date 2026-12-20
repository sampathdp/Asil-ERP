<?php

namespace App\Modules\Sales\Http\Controllers\Concerns;

use App\Modules\Inventory\Http\Controllers\ResolvesInventoryRecords;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

trait ResolvesSalesOrders
{
    use ResolvesInventoryRecords;

    protected function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }

    /** An order the user may see, by public id; anything else is reported as an invalid field. */
    protected function orderInScope(OrganizationMember $user, string $ulid, string $field = 'sales_order_id'): SalesOrder
    {
        $order = SalesScope::documents($user, SalesOrder::query())
            ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->where('ulid', $ulid)->first();
        if ($order === null) {
            throw ValidationException::withMessages([$field => 'The selected order does not exist.']);
        }

        return $order;
    }
}
