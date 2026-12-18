<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Shared\Http\Resources\ApiResource;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/**
 * @mixin StockPosting
 */
class StockPostingResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $costs = InventoryJson::costsVisible($request);
        $total = null;
        if ($this->relationLoaded('movements')) {
            $total = BigDecimal::zero();
            foreach ($this->movements as $movement) {
                $total = $total->plus($movement->total_value);
            }
        }

        return [
            'id' => $this->ulid,
            'posting_type' => $this->posting_type,
            'posting_type_label' => $this->posting_type->label(),
            'reference_number' => $this->reference_number,
            /** YYYY-MM-DD */
            'transaction_date' => $this->transaction_date->toDateString(),
            'posted_at' => $this->posted_at->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'posted_by' => $this->whenLoaded('poster', fn () => InventoryJson::user($this->poster)),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => InventoryJson::warehouse($this->warehouse)),
            /** @var array{id: string, code: string, name: string} */
            'branch' => $this->whenLoaded('branch', fn () => ['id' => $this->branch->ulid, 'code' => $this->branch->code, 'name' => $this->branch->name]),
            /**
             * The document that was posted.
             *
             * @var array{type: string, id: string}
             */
            'source' => ['type' => $this->source_type, 'id' => $this->source_ulid],
            /** @var array{id: string, reference_number: string}|null */
            'reverses' => $this->whenLoaded('reverses', fn () => $this->reverses === null ? null : ['id' => $this->reverses->ulid, 'reference_number' => $this->reverses->reference_number]),
            /** @var array{id: string, reference_number: string}|null */
            'reversed_by' => $this->whenLoaded('reversal', fn () => $this->reversal === null ? null : ['id' => $this->reversal->ulid, 'reference_number' => $this->reversal->reference_number]),
            'notes' => $this->notes,
            /** @var array{amount: string, currency: string}|null Sum of movement values; null without inventory.view_costs. */
            'total_value' => $total === null ? null : InventoryJson::money($total, $this->movements->first()->currency_code ?? 'LKR', $costs),
            'movements' => StockMovementResource::collection($this->whenLoaded('movements')),
        ];
    }
}
