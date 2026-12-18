<?php

namespace App\Modules\SalesRepresentatives;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class SalesRepresentativePermissions
{
    public const VIEW = 'sales_reps.view';

    public const CREATE = 'sales_reps.create';

    public const UPDATE = 'sales_reps.update';

    public const APPROVE = 'sales_reps.approve';

    public const CHANGE_STATUS = 'sales_reps.change_status';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'sales_representatives', 'View sales representatives'),
            new PermissionDefinition(self::CREATE, 'sales_representatives', 'Register sales representatives'),
            new PermissionDefinition(self::UPDATE, 'sales_representatives', 'Update sales representatives', 'Edit details and resubmit rejected registrations.'),
            new PermissionDefinition(self::APPROVE, 'sales_representatives', 'Approve / reject sales representatives'),
            new PermissionDefinition(self::CHANGE_STATUS, 'sales_representatives', 'Activate / deactivate sales representatives'),
        ];
    }
}
