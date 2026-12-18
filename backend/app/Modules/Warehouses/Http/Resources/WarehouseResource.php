<?php

namespace App\Modules\Warehouses\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Http\Request;

/**
 * @mixin Warehouse
 */
class WarehouseResource extends ApiResource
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
            /** @var array{id: string, code: string, name: string} */
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => $this->branch->ulid,
                'code' => $this->branch->code,
                'name' => $this->branch->name,
            ]),
            'phone' => $this->phone,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'district' => $this->district,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
