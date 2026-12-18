<?php

namespace App\Modules\SalesRepresentatives\Data;

final readonly class SalesRepresentativeData
{
    public function __construct(
        public string $name,
        public string $nicNumber,
        public string $phone,
        public string $addressLine1,
        public ?string $email = null,
        public ?string $addressLine2 = null,
        public ?string $city = null,
        public ?string $district = null,
        public ?string $userUlid = null,
        public ?string $nicDocumentUlid = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        return new self(
            name: (string) $validated['name'],
            nicNumber: (string) $validated['nic_number'],
            phone: (string) $validated['phone'],
            addressLine1: (string) $validated['address_line1'],
            email: $validated['email'] ?? null,
            addressLine2: $validated['address_line2'] ?? null,
            city: $validated['city'] ?? null,
            district: $validated['district'] ?? null,
            userUlid: $validated['user_id'] ?? null,
            nicDocumentUlid: $validated['nic_document_id'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function profileAttributes(): array
    {
        return [
            'name' => $this->name,
            'nic_number' => $this->nicNumber,
            'phone' => $this->phone,
            'email' => $this->email,
            'address_line1' => $this->addressLine1,
            'address_line2' => $this->addressLine2,
            'city' => $this->city,
            'district' => $this->district,
        ];
    }
}
