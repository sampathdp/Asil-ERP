<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SupplierCreditNotePolicy extends OrganizationDocumentPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::CREDIT_NOTES_VIEW);
    }

    public function view(OrganizationMember $user, SupplierCreditNote $note): Response
    {
        return $this->allow($user, $note->organization_id, P::CREDIT_NOTES_VIEW);
    }

    public function update(OrganizationMember $user, SupplierCreditNote $note): Response
    {
        return $this->allow($user, $note->organization_id, P::CREDIT_NOTES_CREATE);
    }

    public function approve(OrganizationMember $user, SupplierCreditNote $note): Response
    {
        return $this->allow($user, $note->organization_id, P::CREDIT_NOTES_APPROVE);
    }

    public function post(OrganizationMember $user, SupplierCreditNote $note): Response
    {
        return $this->allow($user, $note->organization_id, P::CREDIT_NOTES_POST);
    }

    public function reverse(OrganizationMember $user, SupplierCreditNote $note): Response
    {
        return $this->allow($user, $note->organization_id, P::CREDIT_NOTES_REVERSE);
    }
}
