<?php

namespace App\Modules\Inventory\Policies;

use App\Modules\Inventory\InventoryPermissions as P;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class StockLedgerPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW_LEDGER);
    }

    public function view(OrganizationMember $user, StockPosting|StockMovement $record): Response
    {
        return $this->inScope($user, $record->organization_id, [$record->warehouse_id], P::VIEW_LEDGER);
    }
}
