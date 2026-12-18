<?php

namespace App\Modules\Identity\Enums;

use App\Modules\Shared\Domain\StateMachine\EnforcesTransitions;
use App\Modules\Shared\Domain\StateMachine\TransitionsState;

enum UserStatus: string implements TransitionsState
{
    use EnforcesTransitions;

    case Active = 'active';
    case Inactive = 'inactive';

    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Active => [self::Inactive],
            self::Inactive => [self::Active],
        };
    }
}
