<?php

namespace App\Modules\Audit;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class AuditPermissions
{
    public const VIEW = 'audit.view';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, 'audit', 'View audit logs', 'Read the audit trail of changes made in the system.'),
        ];
    }
}
