<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\Models\ImportCostCategory;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin ImportCostCategory
 */
class CostCategoryResource extends ApiResource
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
            'cost_group' => $this->cost_group,
            'capitalization_class' => $this->capitalization_class,
            'capitalization_class_label' => $this->capitalization_class->label(),
            'enters_inventory_cost' => $this->capitalization_class->entersInventoryCost(),
            'default_allocation_method' => $this->default_allocation_method,
            'is_active' => $this->is_active,
            'is_system' => $this->is_system,
        ];
    }
}
