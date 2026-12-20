<?php

namespace App\Modules\Sales\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/** open -> completed (every line confirmed) | cancelled. */
enum PickStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Open = 'open';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Open => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
