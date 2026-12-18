<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin StockTransfer
 */
class StockTransferResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $posting = fn ($posting): ?array => $posting === null ? null : ['id' => $posting->ulid, 'reference_number' => $posting->reference_number];

        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, code: string, name: string} */
            'source_warehouse' => $this->whenLoaded('sourceWarehouse', fn () => InventoryJson::warehouse($this->sourceWarehouse)),
            /** @var array{id: string, code: string, name: string} */
            'destination_warehouse' => $this->whenLoaded('destinationWarehouse', fn () => InventoryJson::warehouse($this->destinationWarehouse)),
            /** YYYY-MM-DD */
            'transaction_date' => $this->transaction_date->toDateString(),
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            /** Rejection, cancellation or close-short reason. */
            'status_reason' => $this->status_reason,
            /** @var int */
            'line_count' => $this->whenCounted('lines'),
            'lines' => StockTransferLineResource::collection($this->whenLoaded('lines')),
            'receipts' => StockTransferReceiptResource::collection($this->whenLoaded('receipts')),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => InventoryJson::user($this->creator)),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => InventoryJson::user($this->approver)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'dispatched_by' => $this->whenLoaded('dispatcher', fn () => InventoryJson::user($this->dispatcher)),
            'dispatched_at' => $this->dispatched_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'closed_by' => $this->whenLoaded('closer', fn () => InventoryJson::user($this->closer)),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            /** @var array{id: string, reference_number: string}|null */
            'dispatch_posting' => $this->whenLoaded('dispatchPosting', fn () => $posting($this->dispatchPosting)),
            /** @var array{id: string, reference_number: string}|null */
            'loss_posting' => $this->whenLoaded('lossPosting', fn () => $posting($this->lossPosting)),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
