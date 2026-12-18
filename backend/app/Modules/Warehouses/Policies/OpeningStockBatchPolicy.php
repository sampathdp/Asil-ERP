<?php

namespace App\Modules\Warehouses\Policies;

use App\Modules\Shared\Authorization\ScopesToOrganization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\WarehousePermissions as P;
use Illuminate\Auth\Access\Response;

class OpeningStockBatchPolicy
{
    use ScopesToOrganization;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, OpeningStockBatch $batch): Response
    {
        return $this->scoped($user, $batch, P::VIEW);
    }

    public function prepare(OrganizationMember $user, OpeningStockBatch $batch): Response
    {
        return $this->scoped($user, $batch, P::PREPARE_OPENING_STOCK);
    }

    public function review(OrganizationMember $user, OpeningStockBatch $batch): Response
    {
        return $this->scoped($user, $batch, P::REVIEW_OPENING_STOCK);
    }
}
