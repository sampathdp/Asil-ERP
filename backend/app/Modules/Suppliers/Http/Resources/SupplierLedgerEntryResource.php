<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use Illuminate\Http\Request;

/**
 * @mixin SupplierLedgerEntry
 */
class SupplierLedgerEntryResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'entry_type' => $this->entry_type,
            'entry_type_label' => $this->entry_type->label(),
            /** credit = increases what is owed to the supplier; debit = reduces it. */
            'direction' => $this->direction,
            /** @var array{amount: string, currency: string} */
            'amount' => Amounts::toJson($this->amount),
            'entry_date' => $this->entry_date->toDateString(),
            'source_type' => $this->source_type,
            'source_reference' => $this->source_reference,
            'description' => $this->description,
            'is_reversal' => $this->reverses_entry_id !== null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
