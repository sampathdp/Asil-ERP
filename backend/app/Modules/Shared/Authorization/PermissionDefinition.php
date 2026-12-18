<?php

namespace App\Modules\Shared\Authorization;

/**
 * A permission declared by a module. Permission names are "<resource>.<action>"
 * and are independent of role names; roles are just bundles of permissions.
 */
final readonly class PermissionDefinition
{
    public function __construct(
        public string $name,
        public string $module,
        public string $label,
        public string $description = '',
    ) {}
}
