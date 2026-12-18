<?php

namespace App\Modules\Files\Http\Resources;

use App\Modules\Files\Models\FileRecord;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * Never exposes the storage path or disk.
 *
 * @mixin FileRecord
 */
class FileRecordResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'category' => $this->category->value,
            'is_sensitive' => $this->is_sensitive,
            'original_name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size_bytes' => $this->size_bytes,
            'checksum_sha256' => $this->checksum_sha256,
            'download_url' => route('api.v1.files.download', $this->ulid, false),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
