<?php

namespace App\Modules\System\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Http\Request;

/**
 * @mixin DocumentSequence
 */
class DocumentSequenceResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'document_type' => $this->document_type->value,
            'name' => $this->name,
            'prefix' => $this->prefix,
            'format' => $this->format,
            'padding' => $this->padding,
            'reset_period' => $this->reset_period->value,
            'is_active' => $this->is_active,
            'next_number_preview' => app(DocumentNumberGenerator::class)->preview($this->resource),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
