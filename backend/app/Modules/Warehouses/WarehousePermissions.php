<?php

namespace App\Modules\Warehouses;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class WarehousePermissions
{
    public const VIEW = 'warehouses.view';

    public const CREATE = 'warehouses.create';

    public const UPDATE = 'warehouses.update';

    public const CHANGE_STATUS = 'warehouses.change_status';

    public const MANAGE_LOCATIONS = 'warehouses.manage_locations';

    public const PREPARE_OPENING_STOCK = 'opening_stock.prepare';

    public const REVIEW_OPENING_STOCK = 'opening_stock.review';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'warehouses', 'View warehouses, locations and opening stock'),
            new PermissionDefinition(self::CREATE, 'warehouses', 'Create warehouses'),
            new PermissionDefinition(self::UPDATE, 'warehouses', 'Update warehouses'),
            new PermissionDefinition(self::CHANGE_STATUS, 'warehouses', 'Activate / deactivate warehouses'),
            new PermissionDefinition(self::MANAGE_LOCATIONS, 'warehouses', 'Manage stock locations'),
            new PermissionDefinition(self::PREPARE_OPENING_STOCK, 'warehouses', 'Prepare opening stock', 'Create draft batches, edit lines and submit them.'),
            new PermissionDefinition(self::REVIEW_OPENING_STOCK, 'warehouses', 'Reopen submitted opening stock'),
        ];
    }
}
