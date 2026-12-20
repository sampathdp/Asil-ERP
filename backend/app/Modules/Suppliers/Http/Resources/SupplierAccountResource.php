<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Suppliers\Models\SupplierAccount;
use Illuminate\Http\Request;

/**
 * The account's own fields. Balances are a separate resource because they
 * need their own permission and may be "not available yet".
 *
 * @mixin SupplierAccount
 */
class SupplierAccountResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'account_reference' => $this->account_reference,
            'currency_code' => $this->currency_code,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'internal_notes' => $this->internal_notes,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
