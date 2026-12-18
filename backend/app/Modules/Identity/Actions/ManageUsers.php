<?php

namespace App\Modules\Identity\Actions;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use App\Modules\AccessControl\Services\PrivilegeGuard;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Data\UserData;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\IdentityPermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * User administration. Business rules enforced here (not in controllers):
 *
 *  - new users must change the temporary password on first login;
 *  - role assignment is checked against the actor's own privileges;
 *  - only Super Admins can manage Super Admin accounts;
 *  - users cannot deactivate themselves or remove their own Super Admin role;
 *  - the last active Super Admin can never be removed or deactivated;
 *  - deactivation immediately ends all of the user's sessions and tokens.
 */
final class ManageUsers
{
    public function __construct(
        private readonly PrivilegeGuard $privileges,
        private readonly AuditLogger $audit,
        private readonly SessionManager $sessions,
    ) {}

    public function create(User $actor, UserData $data): User
    {
        $roles = $this->resolveRoles($data->roleIds ?? []);
        $this->privileges->assertCanAssignRoles($actor, $roles);

        return DB::transaction(function () use ($actor, $data, $roles): User {
            $user = new User([
                'name' => $data->name,
                'email' => $data->email,
                'phone' => $data->phone,
            ]);
            $user->forceFill([
                'organization_id' => $actor->organization_id,
                'branch_id' => $this->resolveBranchId($actor, $data->branchId),
                'password' => $data->password,
                'status' => UserStatus::Active,
                'must_change_password' => true,
                'created_by' => $actor->id,
            ])->save();

            $user->syncRoles($roles);

            $this->audit->record('user.created', 'identity', $user, [], [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'branch_id' => $data->branchId,
                'roles' => $roles->pluck('name')->all(),
            ]);

            return $user;
        });
    }

    public function update(User $actor, User $user, UserData $data): User
    {
        $this->assertCanManage($actor, $user);

        $roles = null;
        if ($data->roleIds !== null) {
            if (! $actor->can(IdentityPermissions::USERS_ASSIGN_ROLES)) {
                throw new BusinessRuleViolation('You are not allowed to change user roles.', 'FORBIDDEN', status: 403);
            }
            $roles = $this->resolveRoles($data->roleIds);
            $this->privileges->assertCanAssignRoles($actor, $roles);
        }

        return DB::transaction(function () use ($actor, $user, $data, $roles): User {
            $user->fill(['name' => $data->name, 'email' => $data->email, 'phone' => $data->phone]);
            $user->branch_id = $this->resolveBranchId($actor, $data->branchId);
            $user->save();
            $this->audit->recordUpdate('user.updated', 'identity', $user);

            if ($roles !== null) {
                $this->syncRoles($actor, $user, $roles);
            }

            return $user;
        });
    }

    public function deactivate(User $actor, User $user): User
    {
        $this->assertCanManage($actor, $user);

        if ($actor->is($user)) {
            throw new BusinessRuleViolation('You cannot deactivate your own account.', 'SELF_DEACTIVATION');
        }

        $user->status->assertCanTransitionTo(UserStatus::Inactive);

        return DB::transaction(function () use ($user): User {
            if ($user->isSuperAdmin()) {
                $this->assertAnotherActiveSuperAdminExists($user);
            }

            $user->forceFill(['status' => UserStatus::Inactive, 'deactivated_at' => now()])->save();
            $revoked = $this->sessions->revokeAll($user);

            $this->audit->record('user.deactivated', 'identity', $user,
                ['status' => UserStatus::Active->value],
                ['status' => UserStatus::Inactive->value],
                ['sessions_revoked' => $revoked],
            );

            return $user;
        });
    }

    public function activate(User $actor, User $user): User
    {
        $this->assertCanManage($actor, $user);
        $user->status->assertCanTransitionTo(UserStatus::Active);

        return DB::transaction(function () use ($user): User {
            $user->forceFill(['status' => UserStatus::Active, 'deactivated_at' => null])->save();

            $this->audit->record('user.activated', 'identity', $user,
                ['status' => UserStatus::Inactive->value],
                ['status' => UserStatus::Active->value],
            );

            return $user;
        });
    }

    /**
     * @param  Collection<int, Role>  $roles
     */
    private function syncRoles(User $actor, User $user, Collection $roles): void
    {
        $before = $user->roles()->pluck('name')->sort()->values()->all();
        $after = $roles->pluck('name')->sort()->values()->all();

        if ($before === $after) {
            return;
        }

        $superAdmin = SystemRole::SuperAdmin->value;
        $losesSuperAdmin = in_array($superAdmin, $before, true) && ! in_array($superAdmin, $after, true);

        if ($losesSuperAdmin) {
            if ($actor->is($user)) {
                throw new BusinessRuleViolation('You cannot remove your own Super Admin role.', 'SELF_DEMOTION');
            }
            $this->assertAnotherActiveSuperAdminExists($user);
        }

        // Roles the actor is removing must also be within the actor's privileges.
        $removed = Role::query()->with('permissions')->whereIn('name', array_diff($before, $after))->get();
        $this->privileges->assertCanAssignRoles($actor, $removed);

        $user->syncRoles($roles);

        $this->audit->record('user.roles_changed', 'identity', $user, ['roles' => $before], ['roles' => $after]);
    }

    private function assertCanManage(User $actor, User $user): void
    {
        if ($user->organization_id !== $actor->organization_id) {
            throw new BusinessRuleViolation('User not found.', 'NOT_FOUND', status: 404);
        }

        if ($user->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            throw new BusinessRuleViolation('Only a Super Admin can modify a Super Admin account.', 'PRIVILEGE_ESCALATION', status: 403);
        }
    }

    private function assertAnotherActiveSuperAdminExists(User $except): void
    {
        $role = Role::query()->where('name', SystemRole::SuperAdmin->value)->firstOrFail();

        // Lock the Super Admin role row: concurrent demotions/deactivations of two
        // different Super Admins are serialised, so both cannot pass this check.
        Role::query()->whereKey($role->id)->lockForUpdate()->first();

        $others = User::query()
            ->whereKeyNot($except->id)
            ->where('status', UserStatus::Active)
            ->whereHas('roles', fn ($query) => $query->whereKey($role->id))
            ->count();

        if ($others === 0) {
            throw new BusinessRuleViolation('At least one active Super Admin must remain.', 'LAST_SUPER_ADMIN');
        }
    }

    /**
     * @param  list<string>  $roleIds
     * @return Collection<int, Role>
     */
    private function resolveRoles(array $roleIds): Collection
    {
        $roles = Role::query()->with('permissions')->whereIn('ulid', $roleIds)->get();

        if ($roles->count() !== count(array_unique($roleIds))) {
            throw new BusinessRuleViolation('One or more roles do not exist.', 'VALIDATION_FAILED', ['role_ids' => ['One or more roles do not exist.']]);
        }

        return $roles;
    }

    private function resolveBranchId(User $actor, ?string $branchUlid): ?int
    {
        if ($branchUlid === null) {
            return null;
        }

        $branch = Branch::query()
            ->where('organization_id', $actor->organization_id)
            ->where('ulid', $branchUlid)
            ->first();

        if ($branch === null) {
            throw new BusinessRuleViolation('The selected branch does not exist.', 'VALIDATION_FAILED', ['branch_id' => ['The selected branch does not exist.']]);
        }

        return $branch->id;
    }
}
