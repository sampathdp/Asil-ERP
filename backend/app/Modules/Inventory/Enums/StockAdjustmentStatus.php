<?php

namespace App\Modules\Inventory\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> submitted -> posted (approval posts the stock in the same
 * transaction) -> reversed. A rejected adjustment can be corrected and
 * submitted again. Draft, submitted and rejected adjustments can be cancelled.
 */
enum StockAdjustmentStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case Rejected = 'rejected';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Posted, self::Rejected, self::Cancelled],
            self::Rejected => [self::Submitted, self::Cancelled],
            self::Posted => [self::Reversed],
            self::Cancelled, self::Reversed => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
