<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockTransferReceipt;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin StockTransferReceipt
 */
class StockTransferReceiptResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'reference_number' => $this->reference_number,
            /** YYYY-MM-DD */
            'transaction_date' => $this->transaction_date->toDateString(),
            'notes' => $this->notes,
            /** @var array{id: string, name: string}|null */
            'received_by' => $this->whenLoaded('receiver', fn () => InventoryJson::user($this->receiver)),
            'received_at' => $this->received_at->toIso8601String(),
            /** @var string|null */
            'posting_id' => $this->whenLoaded('posting', fn () => $this->posting?->ulid),
            /** @var list<array{line_id: string, quantity: string}> */
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($line) => [
                'line_id' => $line->line->ulid,
                'quantity' => $line->quantity,
            ])->values()->all()),
        ];
    }
}
