<?php

namespace App\Modules\Purchasing\Http\Resources;

use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin PurchaseOrder
 */
class PurchaseOrderResource extends ApiResource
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
            'supplier' => $this->whenLoaded('supplier', fn () => PurchasingJson::supplier($this->supplier)),
            /** The supplier terms version in force when the order was created or submitted. */
            'supplier_terms_id' => $this->whenLoaded('supplierTerms', fn () => $this->supplierTerms->ulid),
            /** @var array{id: string, code: string, name: string} */
            'warehouse' => $this->whenLoaded('warehouse', fn () => ['id' => $this->warehouse->ulid, 'code' => $this->warehouse->code, 'name' => $this->warehouse->name]),
            /** @var array{id: string, code: string, name: string}|null */
            'location' => $this->whenLoaded('location', fn () => $this->location === null ? null : ['id' => $this->location->ulid, 'code' => $this->location->code, 'name' => $this->location->name]),
            'order_date' => $this->order_date->toDateString(),
            'expected_delivery_date' => $this->expected_delivery_date?->toDateString(),
            'currency_code' => $this->currency_code,
            'supplier_reference' => $this->supplier_reference,
            'internal_reference' => $this->internal_reference,
            'notes' => $this->notes,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            /** Rejection, cancellation or closing reason. */
            'status_reason' => $this->status_reason,
            'revision_no' => $this->revision_no,
            /** @var array{amount: string, currency: string}|null */
            'subtotal' => PurchasingJson::money($request, $this->subtotal, $this->currency_code),
            /** @var array{amount: string, currency: string}|null */
            'discount_total' => PurchasingJson::money($request, $this->discount_total, $this->currency_code),
            /** @var array{amount: string, currency: string}|null */
            'tax_total' => PurchasingJson::money($request, $this->tax_total, $this->currency_code),
            /** @var array{amount: string, currency: string}|null */
            'total' => PurchasingJson::money($request, $this->total, $this->currency_code),
            /** @var int */
            'line_count' => $this->whenCounted('lines'),
            'lines' => PurchaseOrderLineResource::collection($this->whenLoaded('lines')),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'submitted_by' => $this->whenLoaded('submitter', fn () => PurchasingJson::user($this->submitter)),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
