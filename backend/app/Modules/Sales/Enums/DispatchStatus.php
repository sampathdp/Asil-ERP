<?php

namespace App\Modules\Sales\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/** draft -> posted (stock leaves here only) -> reversed. A posted dispatch is immutable. */
enum DispatchStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Posted, self::Cancelled],
            self::Posted => [self::Reversed],
            self::Cancelled, self::Reversed => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
