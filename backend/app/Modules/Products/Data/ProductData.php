<?php

namespace App\Modules\Products\Data;

final readonly class ProductData
{
    public function __construct(
        public string $partNumber,
        public string $description,
        public string $unitUlid,
        public ?string $details = null,
        public ?string $categoryUlid = null,
        public ?string $barcode = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        return new self(
            partNumber: (string) $validated['part_number'],
            description: (string) $validated['description'],
            unitUlid: (string) $validated['unit_of_measure_id'],
            details: $validated['details'] ?? null,
            categoryUlid: $validated['category_id'] ?? null,
            barcode: $validated['barcode'] ?? null,
        );
    }
}
