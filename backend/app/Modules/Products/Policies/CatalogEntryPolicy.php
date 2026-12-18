<?php

namespace App\Modules\Products\Policies;

use App\Modules\Products\ProductPermissions as P;
use App\Modules\Shared\Authorization\ScopesToOrganization;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Product categories and units of measure: readable with products.view,
 * maintained with products.manage_catalog.
 */
class CatalogEntryPolicy
{
    use ScopesToOrganization;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::MANAGE_CATALOG);
    }

    public function update(OrganizationMember $user, Model $entry): Response
    {
        return $this->scoped($user, $entry, P::MANAGE_CATALOG);
    }
}
