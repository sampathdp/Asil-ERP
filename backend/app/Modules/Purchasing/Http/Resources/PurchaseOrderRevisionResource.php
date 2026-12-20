<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\PurchaseOrderRevision;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin PurchaseOrderRevision
 */
class PurchaseOrderRevisionResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $visible = PurchasingJson::pricesVisible($request);

        return [
            'id' => $this->ulid,
            'revision_no' => $this->revision_no,
            'status' => $this->status,
            'reason' => $this->reason,
            /** @var array<string, mixed>|null Proposed header fields and line changes (prices hidden without purchasing.view_prices). */
            'proposed' => $visible ? $this->proposed : null,
            /** @var array<string, mixed>|null Order values replaced by the approval. */
            'before' => $visible ? $this->before : null,
            /** @var array<string, mixed>|null Order values after the approval. */
            'after' => $visible ? $this->after : null,
            /** @var array{id: string, name: string}|null */
            'requested_by' => $this->whenLoaded('requester', fn () => PurchasingJson::user($this->requester)),
            'requested_at' => $this->requested_at->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'decided_by' => $this->whenLoaded('decider', fn () => PurchasingJson::user($this->decider)),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decision_reason' => $this->decision_reason,
        ];
    }
}
