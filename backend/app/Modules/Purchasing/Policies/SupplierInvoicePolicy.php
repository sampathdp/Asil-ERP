<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SupplierInvoicePolicy extends OrganizationDocumentPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::INVOICES_VIEW);
    }

    public function view(OrganizationMember $user, SupplierInvoice $invoice): Response
    {
        return $this->allow($user, $invoice->organization_id, P::INVOICES_VIEW);
    }

    public function update(OrganizationMember $user, SupplierInvoice $invoice): Response
    {
        return $this->allow($user, $invoice->organization_id, P::INVOICES_CREATE);
    }

    public function submit(OrganizationMember $user, SupplierInvoice $invoice): Response
    {
        return $this->allow($user, $invoice->organization_id, P::INVOICES_SUBMIT);
    }

    public function approve(OrganizationMember $user, SupplierInvoice $invoice): Response
    {
        return $this->allow($user, $invoice->organization_id, P::INVOICES_APPROVE);
    }

    public function post(OrganizationMember $user, SupplierInvoice $invoice): Response
    {
        return $this->allow($user, $invoice->organization_id, P::INVOICES_POST);
    }

    public function reverse(OrganizationMember $user, SupplierInvoice $invoice): Response
    {
        return $this->allow($user, $invoice->organization_id, P::INVOICES_REVERSE);
    }
}
