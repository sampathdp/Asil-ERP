<?php

namespace App\Modules\Imports\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/** draft -> pending_review -> approved -> posted -> reversed (cancelled before posting). */
enum CalculationStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Approved = 'approved';
    case Posted = 'posted';
    case Reversed = 'reversed';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingReview, self::Cancelled],
            self::PendingReview => [self::Approved, self::Draft, self::Cancelled],
            self::Approved => [self::Posted, self::Cancelled],
            self::Posted => [self::Reversed],
            self::Reversed, self::Cancelled => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** A calculation that still holds its charges. */
    public function isActive(): bool
    {
        return in_array($this, [self::Draft, self::PendingReview, self::Approved, self::Posted], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
