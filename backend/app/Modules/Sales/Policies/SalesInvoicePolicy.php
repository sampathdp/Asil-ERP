<?php

namespace App\Modules\Sales\Policies;

use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SalesInvoicePolicy extends ScopedSalesPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::INVOICES_VIEW);
    }

    public function view(OrganizationMember $user, SalesInvoice $invoice): Response
    {
        return $this->scoped($user, $invoice, P::INVOICES_VIEW);
    }

    public function issue(OrganizationMember $user, SalesInvoice $invoice): Response
    {
        return $this->scoped($user, $invoice, P::INVOICES_ISSUE);
    }

    public function cancel(OrganizationMember $user, SalesInvoice $invoice): Response
    {
        return $this->scoped($user, $invoice, P::INVOICES_CANCEL);
    }
}
