<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Purchasing\Http\Resources\PurchasingJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin ImportShipmentCost
 */
class CostResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            /** @var array{id: string, code: string, name: string, cost_group: string}|null */
            'category' => $this->whenLoaded('category', fn () => ['id' => $this->category->ulid, 'code' => $this->category->code, 'name' => $this->category->name, 'cost_group' => $this->category->cost_group->value]),
            'description' => $this->description,
            'vendor_name' => $this->vendor_name,
            'vendor_supplier' => $this->whenLoaded('vendorSupplier', fn () => $this->vendorSupplier === null ? null : PurchasingJson::supplier($this->vendorSupplier)),
            'supplier_invoice' => $this->whenLoaded('invoice', fn () => $this->invoice === null ? null : ['id' => $this->invoice->ulid, 'internal_reference' => $this->invoice->internal_reference, 'status' => $this->invoice->status->value]),
            'invoice_reference' => $this->invoice_reference,
            'reference_document' => $this->reference_document,
            'cost_date' => $this->cost_date->toDateString(),
            'amount' => $this->amount,
            'currency_code' => $this->currency_code,
            'exchange_rate' => $this->exchange_rate,
            'exchange_rate_id' => $this->whenLoaded('rate', fn () => $this->rate?->ulid),
            'base_amount' => $this->base_amount,
            'capitalization_class' => $this->capitalization_class,
            'capitalization_class_label' => $this->capitalization_class->label(),
            'enters_inventory_cost' => $this->capitalization_class->entersInventoryCost(),
            'classification_reviewed' => $this->isReviewed(),
            'classification_reviewed_at' => $this->classification_reviewed_at?->toIso8601String(),
            'classification_note' => $this->classification_note,
            'allocation_method' => $this->allocation_method,
            'manual_allocations' => $this->manual_allocations,
            'is_estimate' => $this->is_estimate,
            'assessment_reference' => $this->assessment_reference,
            'status' => $this->status,
            'calculation' => $this->whenLoaded('calculation', fn () => $this->calculation === null ? null : ['id' => $this->calculation->ulid, 'number' => $this->calculation->number, 'status' => $this->calculation->status->value]),
            'notes' => $this->notes,
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
