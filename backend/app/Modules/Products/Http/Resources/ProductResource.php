<?php

namespace App\Modules\Products\Http\Resources;

use App\Modules\Products\Models\Product;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin Product
 */
class ProductResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'part_number' => $this->part_number,
            'description' => $this->description,
            'details' => $this->details,
            /** @var array{id: string, code: string, name: string}|null */
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : [
                'id' => $this->category->ulid,
                'code' => $this->category->code,
                'name' => $this->category->name,
            ]),
            /** @var array{id: string, code: string, name: string, allows_decimal: bool} */
            'unit' => $this->whenLoaded('unit', fn () => [
                'id' => $this->unit->ulid,
                'code' => $this->unit->code,
                'name' => $this->unit->name,
                'allows_decimal' => $this->unit->allows_decimal,
            ]),
            'barcode' => $this->barcode,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
