<?php

namespace App\Modules\Imports\Policies;

use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Inventory\Policies\ScopesToWarehouses;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Auth\Access\Response;

/**
 * Shipments follow the destination warehouse's branch scope (ADR-032); other
 * organisations' records are "not found". Sub-resources (items, costs,
 * documents) authorise through the shipment with the ability they name.
 */
class ShipmentPolicy
{
    use ScopesToWarehouses;

    public function viewAny(OrganizationMember $user): bool
    {
        return $user->can(P::SHIPMENTS_VIEW);
    }

    public function create(OrganizationMember $user): bool
    {
        return $user->can(P::SHIPMENTS_CREATE);
    }

    public function view(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_VIEW);
    }

    public function update(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_UPDATE);
    }

    public function submit(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_SUBMIT);
    }

    public function approve(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_APPROVE);
    }

    public function manageItems(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_MANAGE_ITEMS);
    }

    public function manageStatus(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_MANAGE_STATUS);
    }

    public function manageDocuments(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::SHIPMENTS_MANAGE_DOCUMENTS);
    }

    public function viewCosts(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::COSTS_VIEW);
    }

    public function manageCosts(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::COSTS_MANAGE);
    }

    public function reviewCosts(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::COSTS_REVIEW);
    }

    public function viewLandedCosts(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::LANDED_VIEW);
    }

    public function createLandedCost(OrganizationMember $user, ImportShipment $shipment): Response
    {
        return $this->check($user, $shipment, P::LANDED_CREATE);
    }

    private function check(OrganizationMember $user, ImportShipment $shipment, string $permission): Response
    {
        return $this->inScope($user, $shipment->organization_id, [$shipment->destination_warehouse_id], $permission);
    }
}
