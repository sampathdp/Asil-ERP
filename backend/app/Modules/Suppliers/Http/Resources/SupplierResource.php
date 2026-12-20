<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Http\Request;

/**
 * The supplier profile. Related blocks appear only when the controller loaded
 * them, and the controller loads each one only if the caller holds its
 * permission (contacts, terms, account), so a missing key means "not allowed",
 * never "empty".
 *
 * @mixin Supplier
 */
class SupplierResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'name' => $this->name,
            'supplier_type' => $this->supplier_type,
            'supplier_type_label' => $this->supplier_type->label(),
            'business_registration_number' => $this->business_registration_number,
            'tax_registration_number' => $this->tax_registration_number,
            'contact_person' => $this->contact_person,
            'email' => $this->email,
            'phone' => $this->phone,
            'secondary_phone' => $this->secondary_phone,
            'website' => $this->website,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'state_region' => $this->state_region,
            'postal_code' => $this->postal_code,
            'country_code' => $this->country_code,
            'notes' => $this->notes,
            'internal_description' => $this->internal_description,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** True only for an active supplier: the one state purchasing may use for new documents. */
            'is_usable_for_purchasing' => $this->isUsableForPurchasing(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver === null ? null : [
                'id' => $this->approver->getAttribute('ulid'),
                'name' => $this->approver->getAttribute('name'),
            ]),
            /** @var array{id: string, name: string, email: string|null, mobile: string|null}|null */
            'primary_contact' => $this->whenLoaded('primaryContact', fn () => $this->primaryContact === null ? null : [
                'id' => $this->primaryContact->ulid,
                'name' => $this->primaryContact->name,
                'email' => $this->primaryContact->email,
                'mobile' => $this->primaryContact->mobile,
            ]),
            'current_terms' => SupplierTermsResource::make($this->whenLoaded('currentTerms')),
            'account' => SupplierAccountResource::make($this->whenLoaded('account')),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
