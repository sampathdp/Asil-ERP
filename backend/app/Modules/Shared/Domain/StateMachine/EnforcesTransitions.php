<?php

namespace App\Modules\Shared\Domain\StateMachine;

/**
 * @phpstan-require-implements TransitionsState
 */
trait EnforcesTransitions
{
    public function canTransitionTo(TransitionsState $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function assertCanTransitionTo(TransitionsState $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw InvalidStateTransition::between($this, $target);
        }
    }
}
