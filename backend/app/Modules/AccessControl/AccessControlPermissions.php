<?php

namespace App\Modules\AccessControl;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class AccessControlPermissions
{
    public const ROLES_VIEW = 'roles.view';

    public const ROLES_CREATE = 'roles.create';

    public const ROLES_UPDATE = 'roles.update';

    public const ROLES_DELETE = 'roles.delete';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::ROLES_VIEW, 'access_control', 'View roles and permissions'),
            new PermissionDefinition(self::ROLES_CREATE, 'access_control', 'Create roles'),
            new PermissionDefinition(self::ROLES_UPDATE, 'access_control', 'Edit roles and their permissions', 'Only permissions the editor holds can be granted.'),
            new PermissionDefinition(self::ROLES_DELETE, 'access_control', 'Delete roles', 'System roles and roles in use cannot be deleted.'),
        ];
    }
}
