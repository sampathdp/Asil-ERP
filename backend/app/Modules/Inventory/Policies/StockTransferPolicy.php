<?php

namespace App\Modules\Inventory\Policies;

use App\Modules\Inventory\InventoryPermissions as P;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Both branches see a transfer; the source side prepares, approves and
 * dispatches it, the destination side receives it (decision B9).
 */
class StockTransferPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::TRANSFERS_VIEW);
    }

    public function view(OrganizationMember $user, StockTransfer $transfer): Response
    {
        return $this->inScope($user, $transfer->organization_id, [$transfer->source_warehouse_id, $transfer->destination_warehouse_id], P::TRANSFERS_VIEW);
    }

    public function prepare(OrganizationMember $user, StockTransfer $transfer): Response
    {
        return $this->sourceSide($user, $transfer, P::TRANSFERS_CREATE);
    }

    public function approve(OrganizationMember $user, StockTransfer $transfer): Response
    {
        return $this->sourceSide($user, $transfer, P::TRANSFERS_APPROVE);
    }

    public function dispatch(OrganizationMember $user, StockTransfer $transfer): Response
    {
        return $this->sourceSide($user, $transfer, P::TRANSFERS_DISPATCH);
    }

    public function receive(OrganizationMember $user, StockTransfer $transfer): Response
    {
        $visible = $this->view($user, $transfer);
        if ($visible->denied() && $visible->status() === 404) {
            return $visible;
        }

        return $this->inScope($user, $transfer->organization_id, [$transfer->destination_warehouse_id], P::TRANSFERS_RECEIVE)->allowed()
            ? Response::allow()
            : Response::deny();
    }

    public function closeShort(OrganizationMember $user, StockTransfer $transfer): Response
    {
        return $this->inScope($user, $transfer->organization_id, [$transfer->source_warehouse_id, $transfer->destination_warehouse_id], P::TRANSFERS_APPROVE);
    }

    private function sourceSide(OrganizationMember $user, StockTransfer $transfer, string $permission): Response
    {
        $visible = $this->view($user, $transfer);
        if ($visible->denied() && $visible->status() === 404) {
            return $visible;
        }

        return $this->inScope($user, $transfer->organization_id, [$transfer->source_warehouse_id], $permission)->allowed()
            ? Response::allow()
            : Response::deny();
    }
}
