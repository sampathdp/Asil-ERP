<?php

namespace App\Modules\Suppliers\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * Supplier life cycle:
 *
 *   draft --submit--> pending_approval --approve--> approved --activate--> active <--> inactive
 *                          |      ^
 *                   reject v      | resubmit
 *                        rejected
 *
 * Only an ACTIVE supplier may be used by purchasing. Approval and activation
 * are separate steps on purpose: an approved supplier can be held back until
 * its account, terms and documents are ready.
 */
enum SupplierStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Active = 'active';
    case Inactive = 'inactive';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingApproval],
            self::PendingApproval => [self::Approved, self::Rejected],
            self::Rejected => [self::PendingApproval],
            self::Approved => [self::Active],
            self::Active => [self::Inactive],
            self::Inactive => [self::Active],
        };
    }

    /** The supplier passed approval at some point. */
    public function isApproved(): bool
    {
        return in_array($this, [self::Approved, self::Active, self::Inactive], true);
    }

    /** Profile can be edited with the ordinary update permission. */
    public function isEditableBeforeApproval(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::PendingApproval => 'Pending approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Active => 'Active',
            self::Inactive => 'Inactive',
        };
    }
}
