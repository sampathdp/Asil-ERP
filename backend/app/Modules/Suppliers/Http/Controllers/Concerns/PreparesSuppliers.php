<?php

namespace App\Modules\Suppliers\Http\Controllers\Concerns;

use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Database\Eloquent\Collection;

/**
 * Loads the related blocks a supplier response may carry, each only when the
 * caller holds the permission for it (the resource omits what is not loaded).
 * Loading happens in bulk so lists stay at a fixed number of queries.
 */
trait PreparesSuppliers
{
    /**
     * @param  Collection<int, Supplier>  $suppliers
     * @return Collection<int, Supplier>
     */
    protected function prepare(Collection $suppliers, OrganizationMember $user): Collection
    {
        $suppliers->load('approver:id,ulid,name');

        if ($user->can(P::VIEW_CONTACTS)) {
            $suppliers->load('primaryContact');
        }
        if ($user->can(P::VIEW_ACCOUNTS)) {
            $suppliers->load('account');
        }
        if ($user->can(P::VIEW_TERMS) && $suppliers->isNotEmpty()) {
            $resolver = app(SupplierTermsResolver::class);
            $date = $resolver->businessDate($suppliers->first()->organization_id);
            $current = $resolver->currentFor($suppliers->modelKeys(), $date);
            foreach ($suppliers as $supplier) {
                $supplier->setRelation('currentTerms', $current[$supplier->id] ?? null);
            }
        }

        return $suppliers;
    }

    protected function prepareOne(Supplier $supplier, OrganizationMember $user): Supplier
    {
        /** @var Supplier $prepared */
        $prepared = $this->prepare($supplier->newCollection([$supplier]), $user)->first();

        return $prepared;
    }
}
