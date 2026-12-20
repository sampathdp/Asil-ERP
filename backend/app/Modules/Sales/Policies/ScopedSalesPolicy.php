<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Sales documents inherit the order's visibility: another organisation, another
 * representative's customer or a warehouse outside the user's branch is "not found".
 */
abstract class ScopedSalesPolicy
{
    use ScopesToWarehouses;

    protected function scoped(OrganizationMember $user, Model $document, string $permission): Response
    {
        if (! SalesScope::coversDocument($user, (int) $document->getAttribute('organization_id'), $document->getAttribute('sales_representative_id'), $document->getAttribute('created_by'))) {
            return Response::denyAsNotFound();
        }

        return $this->inScope($user, (int) $document->getAttribute('organization_id'), [(int) $document->getAttribute('warehouse_id')], $permission);
    }
}
