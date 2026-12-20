<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin GoodsReceivedNote
 */
class GoodsReceiptResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'number' => $this->number,
            /** @var array{id: string, number: string, status: string, currency_code: string}|null */
            'purchase_order' => $this->whenLoaded('order', fn () => ['id' => $this->order->ulid, 'number' => $this->order->number, 'status' => $this->order->status->value, 'currency_code' => $this->order->currency_code]),
            /** Revision of the order the receipt was made against. */
            'order_revision_no' => $this->order_revision_no,
            /** @var array{id: string, code: string, name: string} */
            'supplier' => $this->whenLoaded('supplier', fn () => PurchasingJson::supplier($this->supplier)),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            'location' => $this->whenLoaded('location', fn () => $this->location === null ? null : ['id' => $this->location->ulid, 'code' => $this->location->code, 'name' => $this->location->name]),
            'delivery_note_reference' => $this->delivery_note_reference,
            'received_date' => $this->received_date->toDateString(),
            /** @var array{id: string, name: string}|null */
            'received_by' => $this->whenLoaded('receiver', fn () => PurchasingJson::user($this->receiver)),
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** @var int */
            'line_count' => $this->whenCounted('lines'),
            'lines' => GoodsReceiptLineResource::collection($this->whenLoaded('lines')),
            /** @var array{id: string, reference_number: string}|null */
            'posting' => $this->whenLoaded('posting', fn () => $this->posting === null ? null : ['id' => $this->posting->ulid, 'reference_number' => $this->posting->reference_number]),
            'posted_at' => $this->posted_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            /** @var array{id: string, name: string}|null */
            'posted_by' => $this->whenLoaded('poster', fn () => PurchasingJson::user($this->poster)),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
