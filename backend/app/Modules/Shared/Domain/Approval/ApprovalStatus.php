<?php

namespace App\Modules\Shared\Domain\Approval;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * Life cycle of master data that must be approved before use (sales
 * representatives, customers):
 *
 *   pending_approval --approve--> active <--activate/deactivate--> inactive
 *          |  ^
 *   reject v  | resubmit
 *        rejected
 *
 * "Approved" means active or inactive: the record passed approval once.
 */
enum ApprovalStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case PendingApproval = 'pending_approval';
    case Active = 'active';
    case Inactive = 'inactive';
    case Rejected = 'rejected';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingApproval => [self::Active, self::Rejected],
            self::Rejected => [self::PendingApproval],
            self::Active => [self::Inactive],
            self::Inactive => [self::Active],
        };
    }

    public function isApproved(): bool
    {
        return $this === self::Active || $this === self::Inactive;
    }

    public function label(): string
    {
        return match ($this) {
            self::PendingApproval => 'Pending approval',
            self::Active => 'Active',
            self::Inactive => 'Inactive',
            self::Rejected => 'Rejected',
        };
    }
}
