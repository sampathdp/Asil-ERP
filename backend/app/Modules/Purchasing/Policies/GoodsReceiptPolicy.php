<?php

namespace App\Modules\Purchasing\Policies;

use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

class GoodsReceiptPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::GRN_VIEW);
    }

    public function view(OrganizationMember $user, GoodsReceivedNote $note): Response
    {
        return $this->inScope($user, $note->organization_id, [$note->warehouse_id], P::GRN_VIEW);
    }

    public function update(OrganizationMember $user, GoodsReceivedNote $note): Response
    {
        return $this->inScope($user, $note->organization_id, [$note->warehouse_id], P::GRN_CREATE);
    }

    public function submit(OrganizationMember $user, GoodsReceivedNote $note): Response
    {
        return $this->inScope($user, $note->organization_id, [$note->warehouse_id], P::GRN_SUBMIT);
    }

    public function approve(OrganizationMember $user, GoodsReceivedNote $note): Response
    {
        return $this->inScope($user, $note->organization_id, [$note->warehouse_id], P::GRN_APPROVE);
    }

    public function post(OrganizationMember $user, GoodsReceivedNote $note): Response
    {
        return $this->inScope($user, $note->organization_id, [$note->warehouse_id], P::GRN_POST);
    }

    public function reverse(OrganizationMember $user, GoodsReceivedNote $note): Response
    {
        return $this->inScope($user, $note->organization_id, [$note->warehouse_id], P::GRN_REVERSE);
    }
}
