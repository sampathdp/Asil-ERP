<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockTransferLine;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin StockTransferLine
 */
class StockTransferLineResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => $this->whenLoaded('product', fn () => InventoryJson::product($this->product)),
            /** @var array{id: string, code: string, name: string}|null */
            'source_location' => $this->whenLoaded('sourceLocation', fn () => InventoryJson::location($this->sourceLocation)),
            /** @var array{id: string, code: string, name: string}|null */
            'destination_location' => $this->whenLoaded('destinationLocation', fn () => InventoryJson::location($this->destinationLocation)),
            /** Requested (approved) quantity, decimal string. */
            'quantity' => $this->quantity,
            'dispatched_quantity' => $this->dispatched_quantity,
            'received_quantity' => $this->received_quantity,
            /** Written off when the transfer was closed short. */
            'lost_quantity' => $this->lost_quantity,
            /** Dispatched, not yet received or written off. */
            'outstanding_quantity' => (string) $this->outstandingQuantity()->toScale(4),
            /** @var array{amount: string, currency: string}|null Null before dispatch or without inventory.view_costs. */
            'dispatch_unit_cost' => InventoryJson::money($this->dispatch_unit_cost, $this->currency_code, InventoryJson::costsVisible($request)),
            'notes' => $this->notes,
        ];
    }
}
