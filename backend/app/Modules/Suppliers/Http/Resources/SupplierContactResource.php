<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Suppliers\Models\SupplierContact;
use Illuminate\Http\Request;

/**
 * @mixin SupplierContact
 */
class SupplierContactResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'name' => $this->name,
            'designation' => $this->designation,
            'department' => $this->department,
            'email' => $this->email,
            'mobile' => $this->mobile,
            'office_phone' => $this->office_phone,
            'whatsapp_number' => $this->whatsapp_number,
            'notes' => $this->notes,
            'is_primary' => $this->is_primary,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
