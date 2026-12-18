<?php

namespace App\Modules\SalesRepresentatives\Http\Resources;

use App\Modules\Files\Http\Resources\FileRecordResource;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin SalesRepresentative
 */
class SalesRepresentativeResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'name' => $this->name,
            'nic_number' => $this->nic_number,
            'phone' => $this->phone,
            'email' => $this->email,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'district' => $this->district,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** @var array{id: string, name: string}|null */
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : [
                'id' => $this->user->getAttribute('ulid'),
                'name' => $this->user->getAttribute('name'),
            ]),
            'nic_document' => FileRecordResource::make($this->whenLoaded('nicDocument')),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver === null ? null : [
                'id' => $this->approver->getAttribute('ulid'),
                'name' => $this->approver->getAttribute('name'),
            ]),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
