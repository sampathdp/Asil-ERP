<?php

namespace App\Modules\Products\Policies;

use App\Modules\Products\Models\Product;
use App\Modules\Products\ProductPermissions as P;
use App\Modules\Shared\Authorization\ScopesToOrganization;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class ProductPolicy
{
    use ScopesToOrganization;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, Product $product): Response
    {
        return $this->scoped($user, $product, P::VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::CREATE);
    }

    public function update(OrganizationMember $user, Product $product): Response
    {
        return $this->scoped($user, $product, P::UPDATE);
    }

    public function changeStatus(OrganizationMember $user, Product $product): Response
    {
        return $this->scoped($user, $product, P::CHANGE_STATUS);
    }
}
