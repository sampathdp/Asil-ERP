<?php

namespace App\Modules\AccessControl\Actions;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PrivilegeGuard;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates, updates and deletes roles, enforcing:
 *  - permissions granted must be held by the editor (no escalation);
 *  - system roles keep their identifier and cannot be deleted;
 *  - the Super Admin role's permissions are implicit and not editable;
 *  - roles still assigned to users cannot be deleted.
 */
final class SaveRole
{
    public function __construct(
        private readonly PrivilegeGuard $guard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $permissions
     */
    public function create(OrganizationMember $actor, string $displayName, ?string $description, array $permissions): Role
    {
        $this->guard->assertCanGrantPermissions($actor, $permissions);

        return DB::transaction(function () use ($displayName, $description, $permissions): Role {
            $name = Str::snake(Str::lower(trim($displayName)));

            if (Role::query()->where('name', $name)->exists()) {
                throw new BusinessRuleViolation('A role with this name already exists.', 'ROLE_EXISTS', [
                    'display_name' => ['A role with this name already exists.'],
                ]);
            }

            /** @var Role $role */
            $role = Role::query()->create([
                'name' => $name,
                'display_name' => trim($displayName),
                'description' => $description,
                'is_system' => false,
                'guard_name' => Role::GUARD,
            ]);
            $role->syncPermissions($permissions);

            $this->audit->record('role.created', 'access_control', $role, [], [
                'name' => $role->name,
                'display_name' => $role->display_name,
                'permissions' => $permissions,
            ]);

            return $role;
        });
    }

    /**
     * @param  list<string>|null  $permissions  null = leave unchanged
     */
    public function update(OrganizationMember $actor, Role $role, string $displayName, ?string $description, ?array $permissions): Role
    {
        if ($permissions !== null) {
            if ($role->isSuperAdmin()) {
                throw new BusinessRuleViolation('The Super Admin role always has every permission and cannot be edited.', 'SYSTEM_ROLE_LOCKED');
            }

            // The editor must hold both what is being added and what is being
            // removed, so a limited admin cannot strip permissions they cannot manage.
            $current = $role->permissions->pluck('name')->all();
            $this->guard->assertCanGrantPermissions($actor, array_merge(
                array_diff($permissions, $current),
                array_diff($current, $permissions),
            ));
        }

        return DB::transaction(function () use ($role, $displayName, $description, $permissions): Role {
            $before = [
                'display_name' => $role->display_name,
                'description' => $role->description,
                'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
            ];

            $role->fill(['display_name' => trim($displayName), 'description' => $description])->save();

            if ($permissions !== null) {
                $role->syncPermissions($permissions);
                $role->load('permissions');
            }

            $after = [
                'display_name' => $role->display_name,
                'description' => $role->description,
                'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
            ];

            $changedKeys = array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));

            if ($changedKeys !== []) {
                $flipped = array_flip($changedKeys);
                $this->audit->record(
                    'role.updated',
                    'access_control',
                    $role,
                    array_intersect_key($before, $flipped),
                    array_intersect_key($after, $flipped),
                );
            }

            return $role;
        });
    }

    public function delete(Role $role): void
    {
        if ($role->is_system) {
            throw new BusinessRuleViolation('System roles cannot be deleted.', 'SYSTEM_ROLE_LOCKED');
        }

        DB::transaction(function () use ($role): void {
            // Lock the role row so a concurrent assignment cannot slip in.
            Role::query()->whereKey($role->id)->lockForUpdate()->first();

            if ($role->assignedUserCount() > 0) {
                throw new BusinessRuleViolation('This role is assigned to users. Reassign them before deleting it.', 'ROLE_IN_USE');
            }

            $this->audit->record('role.deleted', 'access_control', $role, [
                'name' => $role->name,
                'display_name' => $role->display_name,
                'permissions' => $role->permissions->pluck('name')->all(),
            ]);

            $role->delete();
        });
    }
}
