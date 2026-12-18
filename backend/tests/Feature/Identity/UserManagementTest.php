<?php

namespace Tests\Feature\Identity;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    private function role(SystemRole $role): Role
    {
        return Role::query()->where('name', $role->value)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Saman Perera',
            'email' => 'saman@autodiag.lk',
            'phone' => '+94 77 123 4567',
            'role_ids' => [$this->role(SystemRole::Cashier)->ulid],
            'password' => 'Temporary-Pass123',
            'password_confirmation' => 'Temporary-Pass123',
        ], $overrides);
    }

    #[Test]
    public function listing_users_requires_permission(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Cashier))
            ->getJson('/api/v1/users')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    #[Test]
    public function admins_can_search_filter_sort_and_paginate_users(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin, ['name' => 'Admin Person']);
        $this->userWithRole(SystemRole::Cashier, ['name' => 'Chamari Cashier', 'email' => 'chamari@example.lk']);
        $this->userWithRole(SystemRole::Manager, ['name' => 'Mahesh Manager']);

        $this->actingAs($admin)
            ->getJson('/api/v1/users?search=chamari')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'chamari@example.lk')
            ->assertJsonPath('meta.pagination.total', 1);

        $this->getJson('/api/v1/users?filter[role]=manager')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Mahesh Manager');

        $this->getJson('/api/v1/users?per_page=2&sort=-name')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.pagination.per_page', 2);

        $this->getJson('/api/v1/users?sort=password')->assertStatus(422)->assertJsonValidationErrors('sort');
        $this->getJson('/api/v1/users?filter[password]=x')->assertStatus(422)->assertJsonValidationErrors('filter');
    }

    #[Test]
    public function users_of_another_organization_are_invisible(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $outsider = User::factory()->for(Organization::factory())->create();

        $this->actingAs($admin)->getJson("/api/v1/users/{$outsider->ulid}")->assertStatus(403);
        $this->getJson('/api/v1/users')->assertJsonMissing(['email' => $outsider->email]);
    }

    #[Test]
    public function an_admin_creates_a_user_who_must_change_the_temporary_password(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $branch = Branch::query()->where('code', 'HO')->firstOrFail();

        $response = $this->actingAs($admin)->postJson('/api/v1/users', $this->payload(['branch_id' => $branch->ulid]));

        $response->assertCreated()
            ->assertJsonPath('data.email', 'saman@autodiag.lk')
            ->assertJsonPath('data.must_change_password', true)
            ->assertJsonPath('data.branch.code', 'HO')
            ->assertJsonPath('data.roles.0.name', 'cashier');

        $user = User::query()->where('email', 'saman@autodiag.lk')->firstOrFail();
        $this->assertSame($admin->organization_id, $user->organization_id);
        $this->assertSame($admin->id, $user->created_by);

        $audit = AuditLog::query()->where('event', 'user.created')->where('auditable_id', $user->id)->firstOrFail();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame(['cashier'], $audit->new_values['roles']);
        $this->assertArrayNotHasKey('password', $audit->new_values);
    }

    #[Test]
    public function validation_errors_use_the_standard_envelope(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $this->userWithRole(SystemRole::Cashier, ['email' => 'taken@example.lk']);

        $this->actingAs($admin)->postJson('/api/v1/users', $this->payload(['email' => 'taken@example.lk', 'password' => 'weak', 'password_confirmation' => 'weak']))
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The supplied data is invalid.')
            ->assertJsonValidationErrors(['email', 'password']);
    }

    #[Test]
    public function a_user_cannot_assign_a_role_with_permissions_they_do_not_hold(): void
    {
        $limited = $this->userWithPermissions(['users.view', 'users.create', 'users.assign_roles']);

        $this->actingAs($limited)->postJson('/api/v1/users', $this->payload(['role_ids' => [$this->role(SystemRole::Admin)->ulid]]))
            ->assertStatus(403)
            ->assertJsonPath('code', 'PRIVILEGE_ESCALATION');

        $this->assertDatabaseMissing('users', ['email' => 'saman@autodiag.lk']);
    }

    #[Test]
    public function only_super_admins_can_create_or_manage_super_admins(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $owner = $this->userWithRole(SystemRole::SuperAdmin);

        $this->actingAs($admin)->postJson('/api/v1/users', $this->payload(['role_ids' => [$this->role(SystemRole::SuperAdmin)->ulid]]))
            ->assertStatus(403);

        $this->putJson("/api/v1/users/{$owner->ulid}", ['name' => 'Hijacked', 'email' => $owner->email])
            ->assertStatus(403)
            ->assertJsonPath('code', 'PRIVILEGE_ESCALATION');

        $this->postJson("/api/v1/users/{$owner->ulid}/deactivate")->assertStatus(403);
    }

    #[Test]
    public function deactivation_ends_sessions_and_is_audited_and_reversible(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $cashier = $this->userWithRole(SystemRole::Cashier);
        DB::table('sessions')->insert(['id' => 'cashier-session', 'user_id' => $cashier->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($admin)->postJson("/api/v1/users/{$cashier->ulid}/deactivate")
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->assertDatabaseMissing('sessions', ['id' => 'cashier-session']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user.deactivated', 'auditable_id' => $cashier->id, 'actor_id' => $admin->id]);

        // Deactivating twice is an invalid state transition.
        $this->postJson("/api/v1/users/{$cashier->ulid}/deactivate")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

        $this->postJson("/api/v1/users/{$cashier->ulid}/activate")->assertOk()->assertJsonPath('data.status', 'active');
    }

    #[Test]
    public function users_cannot_deactivate_themselves(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);

        $this->actingAs($admin)->postJson("/api/v1/users/{$admin->ulid}/deactivate")
            ->assertStatus(422)
            ->assertJsonPath('code', 'SELF_DEACTIVATION');
    }

    #[Test]
    public function the_last_active_super_admin_cannot_be_demoted(): void
    {
        $owner = $this->userWithRole(SystemRole::SuperAdmin);
        $otherOwner = $this->userWithRole(SystemRole::SuperAdmin);

        // Two super admins: one may demote the other.
        $this->actingAs($owner)->putJson("/api/v1/users/{$otherOwner->ulid}", [
            'name' => $otherOwner->name,
            'email' => $otherOwner->email,
            'role_ids' => [$this->role(SystemRole::Admin)->ulid],
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'user.roles_changed', 'auditable_id' => $otherOwner->id]);

        // The owner cannot remove their own Super Admin role.
        $this->putJson("/api/v1/users/{$owner->ulid}", [
            'name' => $owner->name,
            'email' => $owner->email,
            'role_ids' => [$this->role(SystemRole::Admin)->ulid],
        ])->assertStatus(422)->assertJsonPath('code', 'SELF_DEMOTION');
    }

    #[Test]
    public function updating_a_user_records_before_and_after_values(): void
    {
        $admin = $this->userWithRole(SystemRole::Admin);
        $cashier = $this->userWithRole(SystemRole::Cashier, ['name' => 'Old Name']);

        $this->actingAs($admin)->putJson("/api/v1/users/{$cashier->ulid}", [
            'name' => 'New Name',
            'email' => $cashier->email,
        ])->assertOk()->assertJsonPath('data.name', 'New Name');

        $audit = AuditLog::query()->where('event', 'user.updated')->where('auditable_id', $cashier->id)->firstOrFail();
        $this->assertSame(['name' => 'Old Name'], $audit->old_values);
        $this->assertSame(['name' => 'New Name'], $audit->new_values);
    }
}
