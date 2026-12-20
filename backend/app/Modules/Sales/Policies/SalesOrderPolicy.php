<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Foreign organisation, another representative's customer or a warehouse
 * outside the user's branch is reported as not found; otherwise the permission decides.
 */
class SalesOrderPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::ORDERS_VIEW);
    }

    public function view(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_VIEW);
    }

    public function update(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_UPDATE);
    }

    public function submit(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_SUBMIT);
    }

    public function approve(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_APPROVE);
    }

    public function reject(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_REJECT);
    }

    public function cancel(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_CANCEL);
    }

    public function revise(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::ORDERS_REVISE);
    }

    public function reserve(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::RESERVATIONS_RESERVE);
    }

    public function release(OrganizationMember $user, SalesOrder $order): Response
    {
        return $this->scoped($user, $order, P::RESERVATIONS_RELEASE);
    }

    private function scoped(OrganizationMember $user, SalesOrder $order, string $permission): Response
    {
        if (! SalesScope::coversDocument($user, $order->organization_id, $order->sales_representative_id, $order->created_by)) {
            return Response::denyAsNotFound();
        }

        return $this->inScope($user, $order->organization_id, [$order->warehouse_id], $permission);
    }
}
