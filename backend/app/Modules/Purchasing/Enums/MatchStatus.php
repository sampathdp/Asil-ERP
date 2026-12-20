<?php

namespace App\Modules\Purchasing\Enums;

enum MatchStatus: string
{
    case PendingMatching = 'pending_matching';
    case Matched = 'matched';
    case MatchedWithVariance = 'matched_with_variance';
    case Disputed = 'disputed';
    case ApprovedWithException = 'approved_with_exception';

    /** Cleared for ordinary posting. */
    public function isClear(): bool
    {
        return $this === self::Matched || $this === self::ApprovedWithException;
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
