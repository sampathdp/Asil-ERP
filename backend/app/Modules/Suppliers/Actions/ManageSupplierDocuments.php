<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Services\FileAttachments;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Enums\SupplierDocumentType;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Links stored files (Files module) to a supplier. The file keeps its own
 * access rules; this module adds the supplier-level ones (see the controller).
 * Removing a document only stamps the link, so who attached what stays on record.
 */
final class ManageSupplierDocuments
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FileAttachments $files,
    ) {}

    public function attach(
        OrganizationMember $actor,
        Supplier $supplier,
        string $fileUlid,
        SupplierDocumentType $type,
        ?string $title,
        ?string $notes,
        ?string $expiresOn,
    ): SupplierDocument {
        return DB::transaction(function () use ($actor, $supplier, $fileUlid, $type, $title, $notes, $expiresOn): SupplierDocument {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            $fileId = $this->files->resolve($fileUlid, FileCategory::SupplierDocument, $actor, 'file_id');
            if ($fileId === null) {
                throw ValidationException::withMessages(['file_id' => 'Select the uploaded file.']);
            }

            $already = SupplierDocument::query()
                ->where('supplier_id', $supplier->id)->where('file_record_id', $fileId)->whereNull('removed_at')->exists();
            if ($already) {
                throw ValidationException::withMessages(['file_id' => 'This file is already attached to the supplier.']);
            }

            $document = new SupplierDocument([
                'document_type' => $type,
                'title' => $title !== null && trim($title) !== '' ? trim($title) : null,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'expires_on' => $expiresOn !== null && $expiresOn !== '' ? Carbon::parse($expiresOn)->toDateString() : null,
            ]);
            $document->supplier_id = $supplier->id;
            $document->file_record_id = $fileId;
            $document->attached_by = (int) $actor->getAuthIdentifier();
            $document->save();

            $this->audit->record('supplier_document.attached', 'suppliers', $supplier, [], [
                'document_type' => $type->value,
                'title' => $document->title,
                'file' => $fileUlid,
            ], ['document' => $document->ulid]);

            return $document->refresh();
        });
    }

    public function remove(OrganizationMember $actor, SupplierDocument $document, string $reason): SupplierDocument
    {
        return DB::transaction(function () use ($actor, $document, $reason): SupplierDocument {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($document->supplier_id);
            $document = SupplierDocument::query()->lockForUpdate()->findOrFail($document->id);

            if ($document->isRemoved()) {
                throw new BusinessRuleViolation('This document has already been removed.', 'DOCUMENT_ALREADY_REMOVED');
            }

            $document->removed_at = now();
            $document->removed_by = (int) $actor->getAuthIdentifier();
            $document->removal_reason = $reason;
            $document->save();

            $this->audit->record('supplier_document.removed', 'suppliers', $supplier, [], [
                'document_type' => $document->document_type->value,
                'title' => $document->title,
            ], ['document' => $document->ulid, 'reason' => $reason]);

            return $document->refresh();
        });
    }
}
