<?php

namespace App\Modules\AccessControl\Services;

use App\Modules\AccessControl\Models\Role;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;

/**
 * Prevents privilege escalation: a user can only hand out permissions they hold
 * themselves, and only a Super Admin can create or manage Super Admins.
 */
final class PrivilegeGuard
{
    /**
     * @param  iterable<string>  $permissionNames
     */
    public function assertCanGrantPermissions(OrganizationMember $actor, iterable $permissionNames): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        $missing = [];
        foreach ($permissionNames as $permission) {
            if (! $actor->can($permission)) {
                $missing[] = $permission;
            }
        }

        if ($missing !== []) {
            throw new BusinessRuleViolation(
                'You cannot grant permissions that you do not have yourself.',
                'PRIVILEGE_ESCALATION',
                ['permissions' => ['Not allowed: '.implode(', ', $missing)]],
                403,
            );
        }
    }

    /**
     * @param  iterable<Role>  $roles
     */
    public function assertCanAssignRoles(OrganizationMember $actor, iterable $roles): void
    {
        foreach ($roles as $role) {
            if ($role->isSuperAdmin() && ! $actor->isSuperAdmin()) {
                throw new BusinessRuleViolation(
                    'Only a Super Admin can assign the Super Admin role.',
                    'PRIVILEGE_ESCALATION',
                    ['role_ids' => ['Only a Super Admin can assign the Super Admin role.']],
                    403,
                );
            }

            $this->assertCanGrantPermissions($actor, $role->permissions->pluck('name'));
        }
    }
}
