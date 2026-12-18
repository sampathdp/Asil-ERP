<?php

namespace App\Modules\Inventory\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> submitted -> approved -> dispatched (in transit) ->
 * partially_received -> received. A transfer with an outstanding quantity can
 * be closed short (the shortage leaves stock). Rejected transfers can be
 * corrected and resubmitted; anything before dispatch can be cancelled.
 */
enum StockTransferStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case Rejected = 'rejected';
    case Approved = 'approved';
    case Cancelled = 'cancelled';
    case Dispatched = 'dispatched';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case ClosedShort = 'closed_short';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Cancelled],
            self::Rejected => [self::Submitted, self::Cancelled],
            self::Approved => [self::Dispatched, self::Cancelled],
            self::Dispatched => [self::PartiallyReceived, self::Received, self::ClosedShort],
            self::PartiallyReceived => [self::PartiallyReceived, self::Received, self::ClosedShort],
            self::Cancelled, self::Received, self::ClosedShort => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }

    public function isInTransit(): bool
    {
        return $this === self::Dispatched || $this === self::PartiallyReceived;
    }

    public function label(): string
    {
        return match ($this) {
            self::PartiallyReceived => 'Partially received',
            self::ClosedShort => 'Closed short',
            default => ucfirst($this->value),
        };
    }
}
