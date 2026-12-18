<?php

namespace App\Modules\Audit\Http\Resources;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'event' => $this->event,
            'module' => $this->module,
            'subject' => $this->auditable_type === null ? null : [
                'type' => $this->auditable_type,
                'id' => $this->auditable_ulid,
            ],
            /** @var array{id: string, name: string}|null */
            'actor' => $this->whenLoaded('actor', fn () => $this->actor === null ? null : [
                'id' => $this->actor->getAttribute('ulid'),
                'name' => $this->actor->getAttribute('name'),
            ]),
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'metadata' => $this->metadata,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'correlation_id' => $this->correlation_id,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
