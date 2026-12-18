<?php

namespace App\Modules\Shared\Domain\StateMachine;

/**
 * Implemented by status enums whose changes follow explicit rules (user status,
 * and later document/approval/payment statuses). Use EnforcesTransitions for
 * the behaviour.
 */
interface TransitionsState
{
    /**
     * States this state may move to.
     *
     * @return list<static>
     */
    public function allowedTransitions(): array;

    public function canTransitionTo(self $target): bool;

    /**
     * @throws InvalidStateTransition
     */
    public function assertCanTransitionTo(self $target): void;
}
