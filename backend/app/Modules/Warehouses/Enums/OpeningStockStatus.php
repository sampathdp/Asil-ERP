<?php

namespace App\Modules\Warehouses\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

/**
 * draft (editable) <-> submitted (locked, ready for posting) -> posted (stock
 * recorded in the ledger; final) -> reversed (the posting was reversed by an
 * opposite posting; final). A posted batch can never be reopened or edited.
 */
enum OpeningStockStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case Posted = 'posted';
    case Reversed = 'reversed';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted],
            self::Submitted => [self::Draft, self::Posted],
            self::Posted => [self::Reversed],
            self::Reversed => [],
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
