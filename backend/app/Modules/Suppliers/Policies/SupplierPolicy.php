<?php

namespace App\Modules\Suppliers\Policies;

use App\Modules\Shared\Authorization\ScopesToOrganization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Auth\Access\Response;

/**
 * One policy for the supplier and everything under it (contacts, documents,
 * terms, bank details, account). Each ability names the permission it needs;
 * a supplier of another organisation is always 404.
 *
 * Suppliers are organisation-wide: they are not bound to a branch (purchasing
 * documents will be scoped by branch and warehouse, not the supplier).
 */
class SupplierPolicy
{
    use ScopesToOrganization;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scoped($user, $supplier, P::VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::CREATE);
    }

    /**
     * Draft and rejected suppliers need suppliers.update; approved ones need
     * suppliers.update_approved. A supplier under review cannot be edited
     * (the action says why).
     */
    public function update(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scoped($user, $supplier, $supplier->status->isApproved() ? P::UPDATE_APPROVED : P::UPDATE);
    }

    public function submit(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scoped($user, $supplier, P::SUBMIT);
    }

    public function approve(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scoped($user, $supplier, P::APPROVE);
    }

    public function reject(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scoped($user, $supplier, P::REJECT);
    }

    public function changeStatus(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scoped($user, $supplier, P::CHANGE_STATUS);
    }

    public function viewContacts(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::VIEW_CONTACTS);
    }

    public function manageContacts(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::MANAGE_CONTACTS);
    }

    public function viewDocuments(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::VIEW_DOCUMENTS);
    }

    public function manageDocuments(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::MANAGE_DOCUMENTS);
    }

    public function viewTerms(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::VIEW_TERMS);
    }

    public function manageTerms(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::MANAGE_TERMS);
    }

    public function viewBankDetails(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::VIEW_BANK_DETAILS);
    }

    public function manageBankDetails(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::MANAGE_BANK_DETAILS);
    }

    public function viewAccount(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::VIEW_ACCOUNTS);
    }

    public function manageAccount(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::MANAGE_ACCOUNTS);
    }

    public function viewTransactions(OrganizationMember $user, Supplier $supplier): Response
    {
        return $this->scopedWithView($user, $supplier, P::VIEW_TRANSACTIONS);
    }

    public function viewReports(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW) && $user->can(P::VIEW_REPORTS);
    }

    /**
     * Sub-resources also require suppliers.view: nobody reaches a supplier's
     * contacts or terms without being allowed to see the supplier at all.
     */
    private function scopedWithView(OrganizationMember $user, Supplier $supplier, string $permission): Response
    {
        $view = $this->scoped($user, $supplier, P::VIEW);
        if (! $view->allowed()) {
            return $view;
        }

        return $this->scoped($user, $supplier, $permission);
    }
}
