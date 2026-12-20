<?php

namespace App\Modules\Sales\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft -> submitted -> approved -> sent -> accepted -> converted. A quotation
 * past its valid_until becomes expired (explicit action or on the next
 * accept/convert attempt). Revising an approved or sent quotation returns it to
 * draft with a numbered revision.
 */
enum QuotationStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Expired = 'expired';
    case Converted = 'converted';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Draft, self::Cancelled],
            self::Approved => [self::Sent, self::Draft, self::Expired, self::Cancelled],
            self::Sent => [self::Accepted, self::Rejected, self::Draft, self::Expired, self::Cancelled],
            self::Accepted => [self::Converted, self::Expired, self::Cancelled],
            self::Rejected, self::Expired, self::Converted, self::Cancelled => [],
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
