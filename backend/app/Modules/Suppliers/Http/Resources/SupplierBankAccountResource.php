<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Suppliers\Models\SupplierBankAccount;
use App\Modules\Suppliers\SupplierPermissions;
use Illuminate\Http\Request;

/**
 * Account number and IBAN appear in full only for holders of
 * suppliers.view_bank_details; everybody else gets the masked number.
 * (The endpoints themselves already require that permission; the check is
 * repeated here so no future endpoint can leak the full values by accident.)
 *
 * @mixin SupplierBankAccount
 */
class SupplierBankAccountResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OrganizationMember|null $user */
        $user = $request->user();
        $full = $user !== null && $user->can(SupplierPermissions::VIEW_BANK_DETAILS);

        return [
            'id' => $this->ulid,
            'account_name' => $this->account_name,
            'bank_name' => $this->bank_name,
            'branch_name' => $this->branch_name,
            'account_number' => $full ? $this->account_number : $this->maskedAccountNumber(),
            'account_number_masked' => $this->maskedAccountNumber(),
            'swift_code' => $this->swift_code,
            'iban' => $full ? $this->iban : ($this->iban === null ? null : '••••'.substr($this->iban, -4)),
            'currency_code' => $this->currency_code,
            'notes' => $this->notes,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
