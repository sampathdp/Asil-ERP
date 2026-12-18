<?php

namespace App\Modules\Pricing;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class PricingPermissions
{
    public const VIEW = 'prices.view';

    public const UPDATE = 'prices.update';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'pricing', 'View product prices and price history'),
            new PermissionDefinition(self::UPDATE, 'pricing', 'Change product prices', 'Creates a new price version; earlier prices stay in the history.'),
        ];
    }
}
