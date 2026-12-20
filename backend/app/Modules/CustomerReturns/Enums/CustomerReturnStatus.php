<?php

namespace App\Modules\CustomerReturns\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> submitted -> approved -> received -> inspected -> completed
 * A return can be rejected at approval, or cancelled any time before its stock is posted.
 * Inspection can be redone until the dispositions are posted.
 */
enum CustomerReturnStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Received = 'received';
    case Inspected = 'inspected';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Draft, self::Cancelled],
            self::Approved => [self::Received, self::Cancelled],
            self::Received => [self::Inspected, self::Cancelled],
            self::Inspected => [self::Inspected, self::Completed, self::Cancelled],
            self::Rejected => [self::Draft],
            self::Completed, self::Cancelled => [],
        };
    }

    /** Statuses in which the return still holds returnable quantity on the invoice. */
    public function holdsQuantity(): bool
    {
        return ! in_array($this, [self::Rejected, self::Cancelled], true);
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
