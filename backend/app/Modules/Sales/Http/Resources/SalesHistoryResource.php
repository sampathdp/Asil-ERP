<?php

namespace App\Modules\Sales\Http\Resources;

use App\Modules\Sales\Models\SalesStatusHistory;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesStatusHistory
 */
class SalesHistoryResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'action' => $this->action,
            'from_status' => $this->from_status,
            'to_status' => $this->to_status,
            'reason' => $this->reason,
            'actor' => $this->whenLoaded('actor', fn () => SalesJson::user($this->actor)),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
