<?php

namespace App\Modules\Customers\Policies;

use App\Modules\Customers\CustomerPermissions as P;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Permission check + organisation scope (foreign records are 404). Editing an
 * approved customer needs customers.update_approved; customers.update only
 * covers registrations that are pending or rejected.
 */
class CustomerPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, P::VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::CREATE);
    }

    public function update(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, $customer->status->isApproved() ? P::UPDATE_APPROVED : P::UPDATE);
    }

    public function resubmit(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, P::UPDATE);
    }

    public function approve(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, P::APPROVE);
    }

    public function changeStatus(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, P::CHANGE_STATUS);
    }

    public function reassign(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, P::REASSIGN);
    }

    public function manageCredit(OrganizationMember $user, Customer $customer): Response
    {
        return $this->scoped($user, $customer, P::MANAGE_CREDIT);
    }

    private function scoped(OrganizationMember $user, Customer $customer, string $permission): Response
    {
        if ($customer->organization_id !== $user->organizationId()) {
            return Response::denyAsNotFound();
        }

        return $user->can($permission) ? Response::allow() : Response::deny();
    }
}
