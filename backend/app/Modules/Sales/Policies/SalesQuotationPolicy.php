<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SalesQuotationPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::QUOTATIONS_VIEW);
    }

    public function view(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_VIEW);
    }

    public function update(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_UPDATE);
    }

    public function submit(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_SUBMIT);
    }

    public function approve(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_APPROVE);
    }

    public function reject(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_REJECT);
    }

    public function cancel(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_CANCEL);
    }

    public function convert(OrganizationMember $user, SalesQuotation $quotation): Response
    {
        return $this->scoped($user, $quotation, P::QUOTATIONS_CONVERT);
    }

    private function scoped(OrganizationMember $user, SalesQuotation $quotation, string $permission): Response
    {
        if (! SalesScope::coversDocument($user, $quotation->organization_id, $quotation->sales_representative_id, $quotation->created_by)) {
            return Response::denyAsNotFound();
        }

        return $this->inScope($user, $quotation->organization_id, [$quotation->warehouse_id], $permission);
    }
}
