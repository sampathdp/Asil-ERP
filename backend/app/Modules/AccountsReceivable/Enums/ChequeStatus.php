<?php

namespace App\Modules\AccountsReceivable\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * received -> deposited -> cleared | dishonoured. A cheque can bounce before
 * or after clearing and can be cancelled while it has not cleared. Only
 * "cleared" reduces the customer's receivable (ADR-061).
 */
enum ChequeStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Received = 'received';
    case Deposited = 'deposited';
    case Cleared = 'cleared';
    case Dishonoured = 'dishonoured';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Received => [self::Deposited, self::Dishonoured, self::Cancelled],
            self::Deposited => [self::Cleared, self::Dishonoured, self::Cancelled],
            self::Cleared => [self::Dishonoured, self::Reversed],
            self::Dishonoured, self::Cancelled, self::Reversed => [],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
