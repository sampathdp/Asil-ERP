<?php

namespace App\Modules\Imports\Http\Resources;

use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Purchasing\Http\Resources\PurchasingJson;
use App\Modules\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/**
 * @mixin ImportExchangeRate
 */
class ExchangeRateResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'currency_code' => $this->currency_code,
            'base_currency_code' => $this->base_currency_code,
            'rate' => $this->rate,
            'effective_date' => $this->effective_date->toDateString(),
            'rate_type' => $this->rate_type,
            'rate_type_label' => $this->rate_type->label(),
            'source' => $this->source,
            'reference' => $this->reference,
            'status' => $this->status,
            'status_label' => $this->status->label(),
            'status_reason' => $this->status_reason,
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('creator', fn () => PurchasingJson::user($this->creator)),
            /** @var array{id: string, name: string}|null */
            'approved_by' => $this->whenLoaded('approver', fn () => PurchasingJson::user($this->approver)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
