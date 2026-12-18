<?php

namespace App\Modules\Organization\Data;

use App\Modules\Organization\Enums\BranchType;

final readonly class BranchData
{
    public function __construct(
        public string $code,
        public string $name,
        public BranchType $type,
        public bool $isActive,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $addressLine1 = null,
        public ?string $addressLine2 = null,
        public ?string $city = null,
        public ?string $district = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        return new self(
            code: strtoupper((string) $validated['code']),
            name: (string) $validated['name'],
            type: BranchType::from((string) $validated['type']),
            isActive: (bool) ($validated['is_active'] ?? true),
            email: $validated['email'] ?? null,
            phone: $validated['phone'] ?? null,
            addressLine1: $validated['address_line1'] ?? null,
            addressLine2: $validated['address_line2'] ?? null,
            city: $validated['city'] ?? null,
            district: $validated['district'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'is_active' => $this->isActive,
            'email' => $this->email,
            'phone' => $this->phone,
            'address_line1' => $this->addressLine1,
            'address_line2' => $this->addressLine2,
            'city' => $this->city,
            'district' => $this->district,
        ];
    }
}
