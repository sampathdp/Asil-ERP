<?php

namespace Tests\Feature\AccessControl;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    #[Test]
    public function the_permission_catalogue_is_grouped_by_module(): void
    {
        $response = $this->actingAs($this->userWithRole(SystemRole::Admin))->getJson('/api/v1/permissions')->assertOk();

        $modules = collect($response->json('data.groups'))->pluck('module')->all();
        $this->assertContains('users', $modules);
        $this->assertContains('access_control', $modules);
        $this->assertContains('roles.update', collect($response->json('data.groups'))->flatMap(fn ($g) => collect($g['permissions'])->pluck('name'))->all());
    }

    #[Test]
    public function an_admin_creates_updates_and_deletes_a_custom_role_with_audit(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $created = $this->postJson('/api/v1/roles', [
            'display_name' => 'Stores Keeper',
            'description' => 'Receives stock',
            'permissions' => ['dashboard.view', 'branches.view'],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'stores_keeper')
            ->assertJsonPath('data.is_system', false)
            ->assertJsonPath('data.permissions', ['branches.view', 'dashboard.view']);

        $id = $created->json('data.id');

        $this->putJson("/api/v1/roles/{$id}", [
            'display_name' => 'Stores Keeper',
            'permissions' => ['dashboard.view'],
        ])->assertOk()->assertJsonPath('data.permissions', ['dashboard.view']);

        $this->assertDatabaseHas('audit_logs', ['event' => 'role.created', 'auditable_ulid' => $id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'role.updated', 'auditable_ulid' => $id]);

        $this->deleteJson("/api/v1/roles/{$id}")->assertOk();
        $this->assertDatabaseMissing('roles', ['ulid' => $id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'role.deleted', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function unknown_permissions_are_rejected(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin))
            ->postJson('/api/v1/roles', ['display_name' => 'Bad', 'permissions' => ['everything.allowed']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('permissions.0');
    }

    #[Test]
    public function a_role_editor_cannot_grant_permissions_they_lack(): void
    {
        $editor = $this->userWithPermissions(['roles.view', 'roles.create', 'roles.update']);

        $this->actingAs($editor)->postJson('/api/v1/roles', [
            'display_name' => 'Sneaky',
            'permissions' => ['users.create'],
        ])->assertStatus(403)->assertJsonPath('code', 'PRIVILEGE_ESCALATION');
    }

    #[Test]
    public function system_roles_cannot_be_deleted_and_super_admin_cannot_be_edited(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::SuperAdmin));
        $manager = Role::query()->where('name', 'manager')->firstOrFail();
        $super = Role::query()->where('name', 'super_admin')->firstOrFail();

        $this->deleteJson("/api/v1/roles/{$manager->ulid}")->assertStatus(422)->assertJsonPath('code', 'SYSTEM_ROLE_LOCKED');
        $this->putJson("/api/v1/roles/{$super->ulid}", ['display_name' => 'Owner', 'permissions' => []])
            ->assertStatus(422)->assertJsonPath('code', 'SYSTEM_ROLE_LOCKED');
    }

    #[Test]
    public function a_role_in_use_cannot_be_deleted(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));
        $role = Role::query()->create(['name' => 'temp_role', 'display_name' => 'Temp', 'guard_name' => 'web']);
        $this->userWithRole('temp_role');

        $this->deleteJson("/api/v1/roles/{$role->ulid}")->assertStatus(422)->assertJsonPath('code', 'ROLE_IN_USE');
    }

    #[Test]
    public function role_management_requires_permission(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Cashier))
            ->postJson('/api/v1/roles', ['display_name' => 'X', 'permissions' => []])
            ->assertStatus(403);
    }

    #[Test]
    public function super_admin_has_every_permission_without_stored_grants(): void
    {
        $owner = $this->userWithRole(SystemRole::SuperAdmin);

        $this->actingAs($owner)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.is_super_admin', true)
            ->assertJsonFragment(['roles.delete']);

        $this->getJson('/api/v1/audit-logs')->assertOk();
    }
}
