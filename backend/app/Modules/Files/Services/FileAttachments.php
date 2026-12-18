<?php

namespace App\Modules\Files\Services;

use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Validation\ValidationException;

/**
 * Resolves a file a business record wants to link (NIC copy, BR copy...).
 *
 * The file must exist in the actor's organisation and have the expected
 * category. A file that is not already linked to the record must have been
 * uploaded by the actor: otherwise anyone able to edit a record could attach,
 * and so expose through the record, a confidential document someone else
 * uploaded for a different purpose.
 */
final class FileAttachments
{
    /**
     * @return int|null internal file id (null clears the link)
     *
     * @throws ValidationException
     */
    public function resolve(
        ?string $fileUlid,
        FileCategory $category,
        OrganizationMember $actor,
        string $field,
        ?int $currentFileId = null,
    ): ?int {
        if ($fileUlid === null || $fileUlid === '') {
            return null;
        }

        $file = FileRecord::query()
            ->where('ulid', $fileUlid)
            ->where('organization_id', $actor->organizationId())
            ->first();

        if ($file === null) {
            throw ValidationException::withMessages([$field => 'The selected file does not exist.']);
        }

        if ($file->id === $currentFileId) {
            return $file->id;
        }

        if ($file->category !== $category) {
            throw ValidationException::withMessages([$field => "The file must be uploaded as \"{$category->label()}\"."]);
        }

        if ($file->uploaded_by !== (int) $actor->getAuthIdentifier()) {
            throw ValidationException::withMessages([$field => 'Upload the document yourself before attaching it.']);
        }

        return $file->id;
    }
}
