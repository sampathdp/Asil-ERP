<?php

namespace App\Modules\CustomerReturns\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/** draft (quantity held) -> issued | cancelled (quantity released). An issued note can still be cancelled until Stage 2.8 posts it. */
enum CreditNoteStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Issued = 'issued';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Issued, self::Cancelled],
            self::Issued => [self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
