<?php

namespace App\Modules\Files\Policies;

use App\Modules\Files\FilePermissions;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Shared\Contracts\OrganizationMember;

class FileRecordPolicy
{
    public function create(OrganizationMember $user): bool
    {
        return $user->can(FilePermissions::UPLOAD);
    }

    /**
     * Same organization, and: the uploader, or a holder of files.view (plus
     * files.view_sensitive for sensitive categories).
     */
    public function view(OrganizationMember $user, FileRecord $file): bool
    {
        if ($file->organization_id !== $user->organizationId()) {
            return false;
        }

        if ($file->uploaded_by === (int) $user->getAuthIdentifier()) {
            return true;
        }

        if (! $user->can(FilePermissions::VIEW)) {
            return false;
        }

        return ! $file->is_sensitive || $user->can(FilePermissions::VIEW_SENSITIVE);
    }
}
