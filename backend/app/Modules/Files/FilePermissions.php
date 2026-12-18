<?php

namespace App\Modules\Files;

use App\Modules\Shared\Authorization\PermissionDefinition;

final class FilePermissions
{
    public const UPLOAD = 'files.upload';

    public const VIEW = 'files.view';

    public const VIEW_SENSITIVE = 'files.view_sensitive';

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::UPLOAD, 'files', 'Upload documents'),
            new PermissionDefinition(self::VIEW, 'files', 'Download general documents'),
            new PermissionDefinition(self::VIEW_SENSITIVE, 'files', 'Download sensitive documents', 'NIC / BR copies, payment slips and other confidential documents.'),
        ];
    }
}
