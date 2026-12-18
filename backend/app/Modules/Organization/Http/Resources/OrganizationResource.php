<?php

namespace App\Modules\Organization\Http\Resources;

use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin Organization
 */
class OrganizationResource extends ApiResource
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
            'legal_name' => $this->legal_name,
            'registration_number' => $this->registration_number,
            'tax_identification_number' => $this->tax_identification_number,
            'base_currency' => $this->base_currency,
            'timezone' => $this->timezone,
            'email' => $this->email,
            'phone' => $this->phone,
            'address_line1' => $this->address_line1,
            'address_line2' => $this->address_line2,
            'city' => $this->city,
            'country_code' => $this->country_code,
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
