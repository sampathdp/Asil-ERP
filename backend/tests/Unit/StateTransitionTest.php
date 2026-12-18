<?php

namespace Tests\Unit;

use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Shared\Authorization\PermissionDefinition;
use App\Modules\Shared\Authorization\PermissionRegistry;
use App\Modules\Shared\Domain\StateMachine\InvalidStateTransition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StateTransitionTest extends TestCase
{
    #[Test]
    public function allowed_transitions_pass_and_others_throw(): void
    {
        $this->assertTrue(UserStatus::Active->canTransitionTo(UserStatus::Inactive));
        $this->assertFalse(UserStatus::Active->canTransitionTo(UserStatus::Active));

        $this->expectException(InvalidStateTransition::class);
        UserStatus::Inactive->assertCanTransitionTo(UserStatus::Inactive);
    }

    #[Test]
    public function the_permission_registry_rejects_malformed_names(): void
    {
        $registry = new PermissionRegistry;
        $registry->register([new PermissionDefinition('stock.adjust', 'inventory', 'Adjust stock')]);

        $this->assertTrue($registry->has('stock.adjust'));

        $this->expectException(InvalidArgumentException::class);
        $registry->register([new PermissionDefinition('Stock Adjust!', 'inventory', 'Bad')]);
    }
}
