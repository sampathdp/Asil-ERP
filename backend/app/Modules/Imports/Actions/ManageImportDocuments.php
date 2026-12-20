<?php

namespace App\Modules\Imports\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Services\FileAttachments;
use App\Modules\Imports\Enums\ImportDocumentType;
use App\Modules\Imports\Models\ImportAttachment;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Shipment and charge documents through the Files module's private storage.
 * The link row is generic (shipment, optional charge): Purchasing can adopt
 * the same approach for its own attachments without new file handling.
 */
final class ManageImportDocuments
{
    public function __construct(private readonly FileAttachments $files, private readonly AuditLogger $audit) {}

    public function attach(OrganizationMember $actor, ImportShipment $shipment, ?ImportShipmentCost $cost, string $fileUlid, ImportDocumentType $type, ?string $notes): ImportAttachment
    {
        return DB::transaction(function () use ($actor, $shipment, $cost, $fileUlid, $type, $notes): ImportAttachment {
            $fileId = $this->files->resolve($fileUlid, FileCategory::ImportDocument, $actor, 'file_id');
            if ($fileId === null) {
                throw new BusinessRuleViolation('Choose an uploaded file.', 'FILE_REQUIRED');
            }
            if (ImportAttachment::query()->where('import_shipment_id', $shipment->id)->where('file_record_id', $fileId)->whereNull('removed_at')->exists()) {
                throw new BusinessRuleViolation('This file is already attached to the shipment.', 'DUPLICATE_ATTACHMENT', status: 409);
            }

            $attachment = new ImportAttachment(['document_type' => $type, 'notes' => $notes]);
            $attachment->organization_id = $shipment->organization_id;
            $attachment->import_shipment_id = $shipment->id;
            $attachment->import_shipment_cost_id = $cost?->id;
            $attachment->file_record_id = $fileId;
            $attachment->attached_by = (int) $actor->getAuthIdentifier();
            $attachment->save();

            $this->audit->record('import_document.attached', 'imports', $shipment, [], ['document_type' => $type->value, 'file' => $fileUlid, 'cost' => $cost?->ulid]);

            return $attachment;
        });
    }

    public function remove(OrganizationMember $actor, ImportAttachment $attachment, string $reason): ImportAttachment
    {
        return DB::transaction(function () use ($actor, $attachment, $reason): ImportAttachment {
            $attachment = ImportAttachment::query()->lockForUpdate()->findOrFail($attachment->id);
            if ($attachment->removed_at !== null) {
                throw new BusinessRuleViolation('The document was already removed.', 'ALREADY_REMOVED', status: 409);
            }
            $attachment->removed_at = now();
            $attachment->removed_by = (int) $actor->getAuthIdentifier();
            $attachment->removal_reason = $reason;
            $attachment->save();
            $this->audit->recordUpdate('import_document.removed', 'imports', $attachment, ['reason' => $reason]);

            return $attachment;
        });
    }
}
