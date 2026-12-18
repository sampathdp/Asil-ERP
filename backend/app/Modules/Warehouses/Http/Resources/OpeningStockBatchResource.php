<?php

namespace App\Modules\Warehouses\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use Illuminate\Http\Request;

/**
 * @mixin OpeningStockBatch
 */
class OpeningStockBatchResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = fn ($model): ?array => $model === null ? null : [
            'id' => $model->getAttribute('ulid'),
            'name' => $model->getAttribute('name'),
        ];

        return [
            'id' => $this->ulid,
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => [
                'id' => $this->warehouse->ulid,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
            ]),
            /** YYYY-MM-DD */
            'as_of_date' => $this->as_of_date->toDateString(),
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'notes' => $this->notes,
            /** @var int */
            'line_count' => $this->whenCounted('lines'),
            'lines' => OpeningStockLineResource::collection($this->whenLoaded('lines')),
            /** @var array{id: string, name: string}|null */
            'prepared_by' => $this->whenLoaded('preparer', fn () => $user($this->preparer)),
            /** @var array{id: string, name: string}|null */
            'submitted_by' => $this->whenLoaded('submitter', fn () => $user($this->submitter)),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            /** Posting reference (OPS-YYYY-NNNNN) once the batch is posted to the stock ledger. */
            'reference_number' => $this->reference_number,
            /** @var array{id: string, name: string}|null */
            'posted_by' => $this->whenLoaded('poster', fn () => $user($this->poster)),
            'posted_at' => $this->posted_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'reversed_by' => $this->whenLoaded('reverser', fn () => $user($this->reverser)),
            'reversed_at' => $this->reversed_at?->toIso8601String(),
            'reversal_reason' => $this->reversal_reason,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
