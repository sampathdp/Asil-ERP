<?php

namespace App\Modules\Inventory\Policies;

use App\Modules\Inventory\InventoryPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use Illuminate\Auth\Access\Response;

class OpeningStockPostingPolicy
{
    use ScopesToWarehouses;

    public function post(OrganizationMember $user, OpeningStockBatch $batch): Response
    {
        return $this->inScope($user, $batch->organization_id, [$batch->warehouse_id], P::POST_OPENING_STOCK);
    }

    public function reverse(OrganizationMember $user, OpeningStockBatch $batch): Response
    {
        return $this->inScope($user, $batch->organization_id, [$batch->warehouse_id], P::REVERSE);
    }
}
