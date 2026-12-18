<?php

namespace App\Modules\Audit\Http\Resources;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * One entry of a record's change history. Unlike AuditLogResource it omits
 * request details (IP address, user agent), which stay behind audit.view.
 *
 * @mixin AuditLog
 */
class RecordHistoryResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'event' => $this->event,
            /** @var array{id: string, name: string}|null */
            'actor' => $this->whenLoaded('actor', fn () => $this->actor === null ? null : [
                'id' => $this->actor->getAttribute('ulid'),
                'name' => $this->actor->getAttribute('name'),
            ]),
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'metadata' => $this->metadata,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
