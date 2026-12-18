<?php

namespace App\Modules\Shared\Domain\StateMachine;

use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use BackedEnum;

final class InvalidStateTransition extends BusinessRuleViolation
{
    public static function between(TransitionsState $from, TransitionsState $to): self
    {
        $fromName = $from instanceof BackedEnum ? (string) $from->value : $from::class;
        $toName = $to instanceof BackedEnum ? (string) $to->value : $to::class;

        return new self("Cannot change status from '{$fromName}' to '{$toName}'.", 'INVALID_STATE_TRANSITION');
    }
}
