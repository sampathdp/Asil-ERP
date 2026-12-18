<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockTransferLine;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Shared\Http\Resources\ApiResource;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/**
 * One transfer line with its document, for the transfer report.
 *
 * @mixin StockTransferLine
 */
class StockTransferReportResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $transfer = $this->transfer;
        $outstanding = $this->outstandingQuantity();

        return [
            'line_id' => $this->ulid,
            /** @var array{id: string, number: string, status: string, status_label: string, transaction_date: string} */
            'transfer' => [
                'id' => $transfer->ulid,
                'number' => $transfer->number,
                'status' => $transfer->status->value,
                'status_label' => $transfer->status->label(),
                'transaction_date' => $transfer->transaction_date->toDateString(),
            ],
            /** @var array{id: string, code: string, name: string} */
            'source_warehouse' => InventoryJson::warehouse($transfer->sourceWarehouse),
            /** @var array{id: string, code: string, name: string} */
            'destination_warehouse' => InventoryJson::warehouse($transfer->destinationWarehouse),
            /** @var array{id: string, part_number: string, description: string, barcode: string|null, unit_code: string, unit_allows_decimal: bool} */
            'product' => InventoryJson::product($this->product),
            'quantity' => $this->quantity,
            'dispatched_quantity' => $this->dispatched_quantity,
            'received_quantity' => $this->received_quantity,
            'lost_quantity' => $this->lost_quantity,
            'outstanding_quantity' => (string) $outstanding->toScale(4),
            /** @var array{amount: string, currency: string}|null Outstanding x dispatch cost. */
            'in_transit_value' => InventoryJson::money(
                $this->dispatch_unit_cost === null ? null : CostCalculator::extend($outstanding, BigDecimal::of($this->dispatch_unit_cost)),
                $this->currency_code,
                InventoryJson::costsVisible($request),
            ),
        ];
    }
}
