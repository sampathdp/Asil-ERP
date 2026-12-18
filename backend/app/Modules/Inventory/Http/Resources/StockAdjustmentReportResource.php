<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockAdjustmentLine;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * One adjustment line with its document, for the adjustment report.
 *
 * @mixin StockAdjustmentLine
 */
class StockAdjustmentReportResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $adjustment = $this->adjustment;

        return [
            'line_id' => $this->ulid,
            /** @var array{id: string, number: string, status: string, reason: string, reason_label: string, transaction_date: string} */
            'adjustment' => [
                'id' => $adjustment->ulid,
                'number' => $adjustment->number,
                'status' => $adjustment->status->value,
                'reason' => $adjustment->reason->value,
                'reason_label' => $adjustment->reason->label(),
                'transaction_date' => $adjustment->transaction_date->toDateString(),
            ],
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => InventoryJson::warehouse($adjustment->warehouse),
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => InventoryJson::product($this->product),
            /** @var array{id: string, code: string, name: string}|null */
            'location' => InventoryJson::location($this->location),
            'direction' => $this->direction,
            'quantity' => $this->quantity,
            /** @var array{amount: string, currency: string}|null Value posted to the ledger; null if not posted or without inventory.view_costs. */
            'posted_value' => InventoryJson::money($this->resource->getAttribute('posted_value'), $this->currency_code, InventoryJson::costsVisible($request)),
        ];
    }
}
