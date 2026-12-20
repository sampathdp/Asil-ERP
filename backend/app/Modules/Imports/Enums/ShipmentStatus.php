<?php

namespace App\Modules\Imports\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * Shipment lifecycle. Status is never written from a request: every change
 * goes through ManageShipments and is checked against allowedTransitions().
 * partially_received / fully_received are additionally checked against the
 * quantities of the linked, posted goods receipts.
 */
enum ShipmentStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Booked = 'booked';
    case InTransit = 'in_transit';
    case Arrived = 'arrived';
    case CustomsProcessing = 'customs_processing';
    case CustomsCleared = 'customs_cleared';
    case PartiallyReceived = 'partially_received';
    case FullyReceived = 'fully_received';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingApproval, self::Cancelled],
            self::PendingApproval => [self::Approved, self::Draft, self::Cancelled],
            self::Approved => [self::Booked, self::Cancelled],
            self::Booked => [self::InTransit, self::Cancelled],
            self::InTransit => [self::Arrived],
            self::Arrived => [self::CustomsProcessing, self::CustomsCleared, self::PartiallyReceived, self::FullyReceived],
            self::CustomsProcessing => [self::CustomsCleared],
            self::CustomsCleared => [self::PartiallyReceived, self::FullyReceived],
            self::PartiallyReceived => [self::FullyReceived, self::Closed],
            self::FullyReceived => [self::Closed],
            self::Closed, self::Cancelled => [],
        };
    }

    /** Statuses a user may request directly (the rest are approval-workflow steps). */
    public function isManualTarget(): bool
    {
        return ! in_array($this, [self::Draft, self::PendingApproval, self::Approved], true);
    }

    /** Header data and item lists may change only before the shipment is approved. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** Lines (items, order links) can still be maintained while goods are on the way. */
    public function acceptsItems(): bool
    {
        return in_array($this, [self::Draft, self::Approved, self::Booked], true);
    }

    public function acceptsCosts(): bool
    {
        return ! in_array($this, [self::Closed, self::Cancelled], true);
    }

    public function acceptsReceipts(): bool
    {
        return in_array($this, [self::Arrived, self::CustomsProcessing, self::CustomsCleared, self::PartiallyReceived, self::FullyReceived, self::InTransit, self::Booked, self::Approved], true);
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Closed, self::Cancelled], true);
    }

    public function reasonRequired(): bool
    {
        return in_array($this, [self::Cancelled, self::Draft, self::Closed], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
