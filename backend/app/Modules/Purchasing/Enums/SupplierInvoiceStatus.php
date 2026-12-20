<?php

namespace App\Modules\Purchasing\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> pending_approval -> approved -> posted -> partially_paid -> fully_paid.
 * Rejected invoices return to draft for correction. A posted invoice is
 * undone only by reversal (nothing allocated to it yet).
 */
enum SupplierInvoiceStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Posted = 'posted';
    case PartiallyPaid = 'partially_paid';
    case FullyPaid = 'fully_paid';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::PendingApproval, self::Cancelled],
            self::PendingApproval => [self::Approved, self::Rejected, self::Cancelled],
            self::Rejected => [self::PendingApproval, self::Cancelled],
            self::Approved => [self::Posted, self::Cancelled],
            self::Posted => [self::PartiallyPaid, self::FullyPaid, self::Reversed],
            self::PartiallyPaid => [self::Posted, self::FullyPaid],
            self::FullyPaid => [self::PartiallyPaid, self::Posted],
            self::Cancelled, self::Reversed => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Rejected;
    }

    /** Posted to the supplier ledger and open for payment. */
    public function isPayable(): bool
    {
        return in_array($this, [self::Posted, self::PartiallyPaid], true);
    }

    public function isPosted(): bool
    {
        return in_array($this, [self::Posted, self::PartiallyPaid, self::FullyPaid], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
