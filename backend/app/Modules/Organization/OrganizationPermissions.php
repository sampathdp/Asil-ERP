<?php

namespace App\Modules\Organization;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class OrganizationPermissions
{
    public const ORGANIZATION_VIEW = 'organization.view';

    public const ORGANIZATION_UPDATE = 'organization.update';

    public const BRANCHES_VIEW = 'branches.view';

    public const BRANCHES_CREATE = 'branches.create';

    public const BRANCHES_UPDATE = 'branches.update';

    public const SETTINGS_VIEW = 'settings.view';

    public const SETTINGS_UPDATE = 'settings.update';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::ORGANIZATION_VIEW, 'organization', 'View company profile'),
            new PermissionDefinition(self::ORGANIZATION_UPDATE, 'organization', 'Update company profile'),
            new PermissionDefinition(self::BRANCHES_VIEW, 'organization', 'View branches'),
            new PermissionDefinition(self::BRANCHES_CREATE, 'organization', 'Create branches'),
            new PermissionDefinition(self::BRANCHES_UPDATE, 'organization', 'Update / deactivate branches'),
            new PermissionDefinition(self::SETTINGS_VIEW, 'organization', 'View business settings', 'Business settings and document numbering.'),
            new PermissionDefinition(self::SETTINGS_UPDATE, 'organization', 'Change business settings', 'Business settings and document numbering.'),
        ];
    }
}
