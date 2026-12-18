<?php

namespace App\Modules\Products\Http\Resources;

use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin ProductCategory
 */
class ProductCategoryResource extends ApiResource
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
            'description' => $this->description,
            /** @var array{id: string, code: string, name: string}|null */
            'parent' => $this->whenLoaded('parent', fn () => $this->parent === null ? null : [
                'id' => $this->parent->ulid,
                'code' => $this->parent->code,
                'name' => $this->parent->name,
            ]),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
