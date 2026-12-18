<?php

namespace App\Modules\Pricing\Http\Resources;

use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Http\Request;

/**
 * @mixin ProductPrice
 */
class ProductPriceResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'price_type' => $this->price_type,
            'price_type_label' => $this->price_type->label(),
            /** @var array{amount: string, currency: string} */
            'price' => Amounts::toJson($this->amount),
            /** YYYY-MM-DD */
            'effective_from' => $this->effective_from->toDateString(),
            'reason' => $this->reason,
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator === null ? null : [
                'id' => $this->creator->getAttribute('ulid'),
                'name' => $this->creator->getAttribute('name'),
            ]),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
