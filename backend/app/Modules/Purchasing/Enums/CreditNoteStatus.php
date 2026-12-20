<?php

namespace App\Modules\Purchasing\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

enum CreditNoteStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingApproval, self::Cancelled],
            self::PendingApproval => [self::Approved, self::Rejected, self::Cancelled],
            self::Rejected => [self::PendingApproval, self::Cancelled],
            self::Approved => [self::Posted, self::Cancelled],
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
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
