<?php

namespace App\Modules\CustomerReturns\Policies;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\Sales\Policies\ScopedSalesPolicy;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class CustomerReturnPolicy extends ScopedSalesPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::VIEW);
    }

    public function view(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::VIEW);
    }

    public function update(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::UPDATE);
    }

    public function submit(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::SUBMIT);
    }

    public function approve(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::APPROVE);
    }

    public function reject(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::REJECT);
    }

    public function cancel(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::CANCEL);
    }

    public function receive(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::RECEIVE);
    }

    public function inspect(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::INSPECT);
    }

    public function dispose(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::DISPOSE);
    }

    public function createCreditNote(OrganizationMember $user, CustomerReturn $return): Response
    {
        return $this->scoped($user, $return, P::CREDIT_NOTES_CREATE);
    }
}
