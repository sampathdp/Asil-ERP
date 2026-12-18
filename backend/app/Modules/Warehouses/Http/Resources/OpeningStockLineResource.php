<?php

namespace App\Modules\Warehouses\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Warehouses\Models\OpeningStockLine;
use Illuminate\Http\Request;

/**
 * @mixin OpeningStockLine
 */
class OpeningStockLineResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            /** @var array{id: string, part_number: string, description: string, unit_code: string} */
            'product' => $this->whenLoaded('product', fn () => [
                'id' => $this->product->ulid,
                'part_number' => $this->product->part_number,
                'description' => $this->product->description,
                'unit_code' => $this->product->unit->code,
            ]),
            /** @var array{id: string, code: string, name: string}|null */
            'location' => $this->whenLoaded('location', fn () => $this->location === null ? null : [
                'id' => $this->location->ulid,
                'code' => $this->location->code,
                'name' => $this->location->name,
            ]),
            /** Decimal string with 4 decimals. */
            'quantity' => $this->quantity,
            /** @var array{amount: string, currency: string}|null */
            'unit_cost' => Amounts::toJson($this->unit_cost),
            'notes' => $this->notes,
        ];
    }
}
