<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class SupplierPaymentPolicy extends OrganizationDocumentPolicy
{
    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::PAYMENTS_VIEW);
    }

    public function view(OrganizationMember $user, SupplierPayment $payment): Response
    {
        return $this->allow($user, $payment->organization_id, P::PAYMENTS_VIEW);
    }

    public function update(OrganizationMember $user, SupplierPayment $payment): Response
    {
        return $this->allow($user, $payment->organization_id, P::PAYMENTS_CREATE);
    }

    public function approve(OrganizationMember $user, SupplierPayment $payment): Response
    {
        return $this->allow($user, $payment->organization_id, P::PAYMENTS_APPROVE);
    }

    public function post(OrganizationMember $user, SupplierPayment $payment): Response
    {
        return $this->allow($user, $payment->organization_id, P::PAYMENTS_POST);
    }

    public function allocate(OrganizationMember $user, SupplierPayment $payment): Response
    {
        return $this->allow($user, $payment->organization_id, P::PAYMENTS_ALLOCATE);
    }

    public function reverse(OrganizationMember $user, SupplierPayment $payment): Response
    {
        return $this->allow($user, $payment->organization_id, P::PAYMENTS_REVERSE);
    }
}
