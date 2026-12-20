<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Suppliers\Models\SupplierDocument;
use Illuminate\Http\Request;

/**
 * The download link points at the supplier-scoped, permission-checked route,
 * never at the generic file route (which needs files.view_sensitive).
 *
 * @mixin SupplierDocument
 */
class SupplierDocumentResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $supplierUlid = (string) $this->resource->getAttribute('supplier_ulid');

        return [
            'id' => $this->ulid,
            'document_type' => $this->document_type,
            'document_type_label' => $this->document_type->label(),
            'title' => $this->title,
            'notes' => $this->notes,
            'expires_on' => $this->expires_on?->toDateString(),
            'file_name' => $this->file->original_name,
            'mime_type' => $this->file->mime_type,
            'size_bytes' => $this->file->size_bytes,
            'download_url' => route('api.v1.suppliers.documents.download', [$supplierUlid, $this->ulid], false),
            /** @var array{id: string, name: string}|null */
            'attached_by' => $this->whenLoaded('attacher', fn () => $this->attacher === null ? null : [
                'id' => $this->attacher->getAttribute('ulid'),
                'name' => $this->attacher->getAttribute('name'),
            ]),
            'is_removed' => $this->isRemoved(),
            'removed_at' => $this->removed_at?->toIso8601String(),
            'removal_reason' => $this->removal_reason,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
