<?php

namespace App\Modules\Suppliers\Data;

use App\Modules\Suppliers\Enums\SupplierType;

/**
 * Validated supplier profile input (everything except status, code and terms).
 */
final readonly class SupplierData
{
    private const FIELDS = [
        'name', 'business_registration_number', 'tax_registration_number', 'contact_person', 'email', 'phone',
        'secondary_phone', 'website', 'address_line1', 'address_line2', 'city', 'state_region', 'postal_code',
        'country_code', 'notes', 'internal_description',
    ];

    /**
     * @param  array<string, string|null>  $attributes
     */
    private function __construct(public SupplierType $type, public array $attributes) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        $attributes = [];
        foreach (self::FIELDS as $field) {
            $value = $validated[$field] ?? null;
            $attributes[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        return new self(SupplierType::from((string) $validated['supplier_type']), $attributes);
    }

    /**
     * @return array<string, mixed>
     */
    public function profileAttributes(): array
    {
        return [...$this->attributes, 'supplier_type' => $this->type];
    }
}
