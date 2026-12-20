<?php

namespace App\Modules\Purchasing\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> pending_approval -> approved -> partially_received -> fully_received -> closed.
 * A rejected order is corrected and resubmitted. Cancelling after goods were
 * received stops the remainder; received quantities and stock stay.
 */
enum PurchaseOrderStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case PartiallyReceived = 'partially_received';
    case FullyReceived = 'fully_received';
    case Cancelled = 'cancelled';
    case Closed = 'closed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingApproval, self::Cancelled],
            self::PendingApproval => [self::Approved, self::Rejected, self::Cancelled],
            self::Rejected => [self::PendingApproval, self::Cancelled],
            self::Approved => [self::PartiallyReceived, self::FullyReceived, self::Cancelled, self::Closed],
            self::PartiallyReceived => [self::PartiallyReceived, self::FullyReceived, self::Cancelled, self::Closed],
            self::FullyReceived => [self::PartiallyReceived, self::Closed],
            self::Cancelled, self::Closed => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }

    /** Goods may be received against the order. */
    public function acceptsReceipts(): bool
    {
        return in_array($this, [self::Approved, self::PartiallyReceived], true);
    }

    /** The order has been approved at some point (it may have been received, cancelled short or closed). */
    public function isApprovedFamily(): bool
    {
        return in_array($this, [self::Approved, self::PartiallyReceived, self::FullyReceived, self::Closed], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
