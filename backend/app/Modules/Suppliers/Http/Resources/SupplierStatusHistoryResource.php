<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Suppliers\Models\SupplierStatusHistory;
use Illuminate\Http\Request;

/**
 * @mixin SupplierStatusHistory
 */
class SupplierStatusHistoryResource extends ApiResource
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
            'performed_by' => $this->whenLoaded('performer', fn () => $this->performer === null ? null : [
                'id' => $this->performer->getAttribute('ulid'),
                'name' => $this->performer->getAttribute('name'),
            ]),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
