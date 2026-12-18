<?php

namespace App\Modules\Products\Http\Resources;

use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin UnitOfMeasure
 */
class UnitOfMeasureResource extends ApiResource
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
            'allows_decimal' => $this->allows_decimal,
            'is_active' => $this->is_active,
        ];
    }
}
