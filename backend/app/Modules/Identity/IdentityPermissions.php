<?php

namespace App\Modules\Identity;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class IdentityPermissions
{
    public const DASHBOARD_VIEW = 'dashboard.view';

    public const USERS_VIEW = 'users.view';

    public const USERS_CREATE = 'users.create';

    public const USERS_UPDATE = 'users.update';

    public const USERS_DEACTIVATE = 'users.deactivate';

    public const USERS_ASSIGN_ROLES = 'users.assign_roles';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::DASHBOARD_VIEW, 'dashboard', 'View dashboard'),
            new PermissionDefinition(self::USERS_VIEW, 'users', 'View users'),
            new PermissionDefinition(self::USERS_CREATE, 'users', 'Create users'),
            new PermissionDefinition(self::USERS_UPDATE, 'users', 'Edit user details'),
            new PermissionDefinition(self::USERS_DEACTIVATE, 'users', 'Activate / deactivate users', 'Deactivation signs the user out everywhere.'),
            new PermissionDefinition(self::USERS_ASSIGN_ROLES, 'users', 'Assign roles to users', 'Only roles whose permissions the assigner holds.'),
        ];
    }
}
