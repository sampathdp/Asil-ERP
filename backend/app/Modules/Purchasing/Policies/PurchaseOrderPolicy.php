<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Orders of another organisation, or of warehouses outside the user's branch,
 * are reported as not found; otherwise the permission decides.
 */
class PurchaseOrderPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::ORDERS_VIEW);
    }

    public function view(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_VIEW);
    }

    public function update(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_UPDATE);
    }

    public function submit(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_SUBMIT);
    }

    public function approve(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_APPROVE);
    }

    public function reject(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_REJECT);
    }

    public function cancel(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_CANCEL);
    }

    public function amend(OrganizationMember $user, PurchaseOrder $order): Response
    {
        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], P::ORDERS_AMEND);
    }
}
