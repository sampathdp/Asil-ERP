<?php

namespace App\Modules\Imports\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

enum RateStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingApproval => [self::Approved, self::Rejected],
            self::Approved, self::Rejected => [],
        };
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
