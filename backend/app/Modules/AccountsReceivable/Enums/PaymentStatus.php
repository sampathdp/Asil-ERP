<?php

namespace App\Modules\AccountsReceivable\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> submitted -> verified (posted to the ledger) | rejected.
 * A cheque goes submitted -> pending_clearance (accepted, not money yet)
 * -> verified when it clears. A verified payment can be reversed.
 */
enum PaymentStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case PendingClearance = 'pending_clearance';
    case Verified = 'verified';
    case Rejected = 'rejected';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted],
            self::Submitted => [self::Verified, self::PendingClearance, self::Rejected],
            self::PendingClearance => [self::Verified, self::Rejected],
            self::Verified => [self::Reversed],
            self::Rejected, self::Reversed => [],
        };
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
