<?php

namespace App\Modules\Products;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class ProductPermissions
{
    public const VIEW = 'products.view';

    public const CREATE = 'products.create';

    public const UPDATE = 'products.update';

    public const CHANGE_STATUS = 'products.change_status';

    public const MANAGE_CATALOG = 'products.manage_catalog';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'products', 'View products, categories and units'),
            new PermissionDefinition(self::CREATE, 'products', 'Create products'),
            new PermissionDefinition(self::UPDATE, 'products', 'Update products'),
            new PermissionDefinition(self::CHANGE_STATUS, 'products', 'Activate / deactivate products'),
            new PermissionDefinition(self::MANAGE_CATALOG, 'products', 'Manage product categories and units of measure'),
        ];
    }
}
