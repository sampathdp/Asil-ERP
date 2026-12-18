<?php

namespace App\Modules\Customers\Http\Resources;

use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Http\Resources\FileRecordResource;
use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Http\Request;

/**
 * @mixin Customer
 */
class CustomerResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'shop_name' => $this->shop_name,
            'owner_name' => $this->owner_name,
            'br_number' => $this->br_number,
            'owner_nic_number' => $this->owner_nic_number,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'district' => $this->district,
            /** Decimal degrees as strings, or null. */
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'phone' => $this->phone,
            'email' => $this->email,
            'whatsapp_number' => $this->whatsapp_number,
            /** @var array{id: string, code: string, name: string}|null */
            'sales_representative' => $this->whenLoaded('salesRepresentative', fn () => $this->salesRepresentative === null ? null : [
                'id' => $this->salesRepresentative->ulid,
                'code' => $this->salesRepresentative->code,
                'name' => $this->salesRepresentative->name,
            ]),
            /** @var array{amount: string, currency: string} */
            'credit_limit' => Amounts::toJson($this->credit_limit),
            'credit_period_days' => $this->credit_period_days,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            'br_document' => FileRecordResource::make($this->whenLoaded('brDocument')),
            'owner_nic_document' => FileRecordResource::make($this->whenLoaded('ownerNicDocument')),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver === null ? null : [
                'id' => $this->approver->getAttribute('ulid'),
                'name' => $this->approver->getAttribute('name'),
            ]),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
