<?php

namespace Tests\Feature\System;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Identity\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IdempotencyTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function payload(string $email = 'retry@example.lk'): array
    {
        return [
            'name' => 'Retry User',
            'email' => $email,
            'role_ids' => [Role::query()->where('name', 'cashier')->value('ulid')],
            'password' => 'Temporary-Pass123',
            'password_confirmation' => 'Temporary-Pass123',
        ];
    }

    #[Test]
    public function retrying_with_the_same_key_replays_the_response_without_side_effects(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));
        $headers = ['Idempotency-Key' => '01JZ0000000000000000000001'];

        $first = $this->postJson('/api/v1/users', $this->payload(), $headers)->assertCreated();
        $second = $this->postJson('/api/v1/users', $this->payload(), $headers)->assertCreated();

        $second->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, User::query()->where('email', 'retry@example.lk')->count());
    }

    #[Test]
    public function reusing_a_key_for_a_different_request_is_rejected(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));
        $headers = ['Idempotency-Key' => '01JZ0000000000000000000002'];

        $this->postJson('/api/v1/users', $this->payload('a@example.lk'), $headers)->assertCreated();
        $this->postJson('/api/v1/users', $this->payload('b@example.lk'), $headers)
            ->assertStatus(422)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    }

    #[Test]
    public function failed_validation_is_replayed_but_a_new_key_can_retry(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $this->postJson('/api/v1/users', ['name' => ''], ['Idempotency-Key' => '01JZ0000000000000000000003'])->assertStatus(422);
        $this->postJson('/api/v1/users', $this->payload(), ['Idempotency-Key' => '01JZ0000000000000000000004'])->assertCreated();
    }

    #[Test]
    public function malformed_keys_are_rejected(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $this->postJson('/api/v1/users', $this->payload(), ['Idempotency-Key' => 'bad key!'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_INVALID');
    }
}
