<?php

namespace App\Modules\Suppliers\Http\Resources;

use App\Modules\Shared\Http\Resources\ApiResource;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Models\SupplierTerms;
use Illuminate\Http\Request;

/**
 * @mixin SupplierTerms
 */
class SupplierTermsResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'effective_from' => $this->effective_from->toDateString(),
            'payment_terms_type' => $this->payment_terms_type,
            'payment_terms_label' => $this->payment_terms_type->label(),
            'credit_period_days' => $this->credit_period_days,
            /** @var array{amount: string, currency: string}|null */
            'credit_limit' => Amounts::toJson($this->credit_limit),
            'payment_due_days' => $this->payment_due_days,
            /** ISO 4217 transaction currency. */
            'currency_code' => $this->currency_code,
            'default_payment_method' => $this->default_payment_method,
            'payment_instructions' => $this->payment_instructions,
            'payment_terms_notes' => $this->payment_terms_notes,
            'delivery_terms' => $this->delivery_terms,
            'general_conditions' => $this->general_conditions,
            'internal_remarks' => $this->internal_remarks,
            'change_reason' => $this->change_reason,
            /** True for the version in force today (history listing only). */
            'is_current' => (bool) ($this->resource->getAttributes()['is_current'] ?? false),
            /** @var array{id: string, name: string}|null */
            'created_by' => $this->whenLoaded('author', fn () => $this->author === null ? null : [
                'id' => $this->author->getAttribute('ulid'),
                'name' => $this->author->getAttribute('name'),
            ]),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
