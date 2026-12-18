<?php

namespace App\Modules\Customers\Data;

/**
 * Editable customer profile (everything except representative, credit terms
 * and status, which have their own actions and permissions).
 */
final readonly class CustomerData
{
    public function __construct(
        public string $shopName,
        public string $ownerName,
        public string $addressLine1,
        public string $phone,
        public ?string $brNumber = null,
        public ?string $ownerNicNumber = null,
        public ?string $addressLine2 = null,
        public ?string $city = null,
        public ?string $district = null,
        public ?string $latitude = null,
        public ?string $longitude = null,
        public ?string $email = null,
        public ?string $whatsappNumber = null,
        public ?string $brDocumentUlid = null,
        public ?string $ownerNicDocumentUlid = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        $coordinate = fn (string $key): ?string => isset($validated[$key]) ? (string) $validated[$key] : null;

        return new self(
            shopName: (string) $validated['shop_name'],
            ownerName: (string) $validated['owner_name'],
            addressLine1: (string) $validated['address_line1'],
            phone: (string) $validated['phone'],
            brNumber: $validated['br_number'] ?? null,
            ownerNicNumber: $validated['owner_nic_number'] ?? null,
            addressLine2: $validated['address_line2'] ?? null,
            city: $validated['city'] ?? null,
            district: $validated['district'] ?? null,
            latitude: $coordinate('latitude'),
            longitude: $coordinate('longitude'),
            email: $validated['email'] ?? null,
            whatsappNumber: $validated['whatsapp_number'] ?? null,
            brDocumentUlid: $validated['br_document_id'] ?? null,
            ownerNicDocumentUlid: $validated['owner_nic_document_id'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function profileAttributes(): array
    {
        return [
            'shop_name' => $this->shopName,
            'owner_name' => $this->ownerName,
            'br_number' => $this->brNumber,
            'owner_nic_number' => $this->ownerNicNumber,
            'address_line1' => $this->addressLine1,
            'address_line2' => $this->addressLine2,
            'city' => $this->city,
            'district' => $this->district,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'phone' => $this->phone,
            'email' => $this->email,
            'whatsapp_number' => $this->whatsappNumber,
        ];
    }
}
