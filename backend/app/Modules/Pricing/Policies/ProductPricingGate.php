<?php

namespace App\Modules\Pricing\Policies;

use App\Modules\Pricing\PricingPermissions as P;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Authorization\ScopesToOrganization;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Abilities "viewPrices" / "updatePrices" on a product: pricing permission +
 * the product's organisation scope.
 */
class ProductPricingGate
{
    use ScopesToOrganization;

    public function view(OrganizationMember $user, Product $product): Response
    {
        return $this->scoped($user, $product, P::VIEW);
    }

    public function update(OrganizationMember $user, Product $product): Response
    {
        return $this->scoped($user, $product, P::UPDATE);
    }
}
