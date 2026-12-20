<?php

namespace App\Modules\Sales\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/** draft (quantities are held) -> issued | cancelled (quantities are released). */
enum SalesInvoiceStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Issued = 'issued';
    case Cancelled = 'cancelled';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Issued, self::Cancelled],
            self::Issued => [self::Cancelled],
            self::Cancelled => [],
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
