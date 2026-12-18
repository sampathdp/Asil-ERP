<?php

namespace App\Modules\Inventory\Http\Resources;

use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin StockAdjustment
 */
class StockAdjustmentResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => InventoryJson::warehouse($this->warehouse)),
            /** YYYY-MM-DD */
            'transaction_date' => $this->transaction_date->toDateString(),
            'reason' => $this->reason,
            'reason_label' => $this->reason->label(),
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            /** Rejection, cancellation or reversal reason. */
            'status_reason' => $this->status_reason,
            /** @var int */
            'line_count' => $this->whenCounted('lines'),
            'lines' => StockAdjustmentLineResource::collection($this->whenLoaded('lines')),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => InventoryJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'submitted_by' => $this->whenLoaded('submitter', fn () => InventoryJson::user($this->submitter)),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => InventoryJson::user($this->approver)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'rejected_by' => $this->whenLoaded('rejecter', fn () => InventoryJson::user($this->rejecter)),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'reversed_by' => $this->whenLoaded('reverser', fn () => InventoryJson::user($this->reverser)),
            'reversed_at' => $this->reversed_at?->toIso8601String(),
            /** @var array{id: string, reference_number: string}|null */
            'posting' => $this->whenLoaded('posting', fn () => $this->posting === null ? null : ['id' => $this->posting->ulid, 'reference_number' => $this->posting->reference_number]),
            /** @var array{id: string, reference_number: string}|null */
            'reversal_posting' => $this->whenLoaded('reversalPosting', fn () => $this->reversalPosting === null ? null : ['id' => $this->reversalPosting->ulid, 'reference_number' => $this->reversalPosting->reference_number]),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
