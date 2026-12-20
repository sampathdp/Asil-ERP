<?php

namespace App\Modules\Purchasing\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * pending -> deposited -> cleared. A cheque bounces before or after clearing
 * (after clearing it is reversed in the ledger) and can be cancelled while pending.
 */
enum ChequeStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Pending = 'pending';
    case Deposited = 'deposited';
    case Cleared = 'cleared';
    case Bounced = 'bounced';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Deposited, self::Cleared, self::Bounced, self::Cancelled],
            self::Deposited => [self::Cleared, self::Bounced],
            self::Cleared => [self::Bounced],
            self::Bounced, self::Cancelled => [],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
