<?php

namespace App\Modules\Warehouses\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Http\Request;

/**
 * @mixin WarehouseLocation
 */
class WarehouseLocationResource extends ApiResource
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
            'type' => $this->type,
            'type_label' => $this->type->label(),
            /** Public id of the parent location, null at the top level. */
            'parent_id' => $this->whenLoaded('parent', fn () => $this->parent?->ulid),
            'is_active' => $this->is_active,
            'is_saleable' => $this->is_saleable,
        ];
    }
}
