<?php

namespace App\Modules\Customers;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class CustomerPermissions
{
    public const VIEW = 'customers.view';

    public const CREATE = 'customers.create';

    public const UPDATE = 'customers.update';

    public const UPDATE_APPROVED = 'customers.update_approved';

    public const APPROVE = 'customers.approve';

    public const CHANGE_STATUS = 'customers.change_status';

    public const REASSIGN = 'customers.reassign';

    public const MANAGE_CREDIT = 'customers.manage_credit';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'customers', 'View customers'),
            new PermissionDefinition(self::CREATE, 'customers', 'Register customers'),
            new PermissionDefinition(self::UPDATE, 'customers', 'Edit customers awaiting approval', 'Edit pending or rejected registrations and resubmit them.'),
            new PermissionDefinition(self::UPDATE_APPROVED, 'customers', 'Edit approved customers', 'Change the details of customers that have already been approved.'),
            new PermissionDefinition(self::APPROVE, 'customers', 'Approve / reject customers'),
            new PermissionDefinition(self::CHANGE_STATUS, 'customers', 'Activate / deactivate customers'),
            new PermissionDefinition(self::REASSIGN, 'customers', 'Reassign sales representative', 'Requires a recorded reason.'),
            new PermissionDefinition(self::MANAGE_CREDIT, 'customers', 'Change credit limit and period', 'Requires a recorded reason.'),
        ];
    }
}
