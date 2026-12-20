<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\Models\ImportAttachment;
use App\Modules\Purchasing\Http\Resources\PurchasingJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin ImportAttachment
 */
class AttachmentResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'document_type' => $this->document_type,
            'document_type_label' => $this->document_type->label(),
            'cost_id' => $this->whenLoaded('cost', fn () => $this->cost?->ulid),
            'notes' => $this->notes,
            'file_name' => $this->file->original_name,
            'mime_type' => $this->file->mime_type,
            'size' => $this->file->size_bytes,
            'removed_at' => $this->removed_at?->toIso8601String(),
            'removal_reason' => $this->removal_reason,
            /** @var array{id: string, name: string}|null */
            'attached_by' => $this->whenLoaded('attacher', fn () => PurchasingJson::user($this->attacher)),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
