<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\Models\ImportShipmentStatusHistory;
use App\Modules\Purchasing\Http\Resources\PurchasingJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin ImportShipmentStatusHistory
 */
class ShipmentHistoryResource extends ApiResource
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
            /** @var array{id: string, name: string}|null */
            'actor' => $this->whenLoaded('actor', fn () => PurchasingJson::user($this->actor)),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
