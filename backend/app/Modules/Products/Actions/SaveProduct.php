<?php

namespace App\Modules\Products\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Products\Contracts\ProductStockGuard;
use App\Modules\Products\Data\ProductData;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and edits products.
 *
 * - Part numbers are unique per organisation after normalisation (see
 *   Product::normalizePartNumber); the unique index is the final guard.
 * - A newly chosen category or unit must be active; an inactive one that is
 *   already on the product may stay.
 */
final class SaveProduct
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProductStockGuard $stockGuard,
    ) {}

    public function create(OrganizationMember $actor, ProductData $data): Product
    {
        return DB::transaction(function () use ($actor, $data): Product {
            $product = new Product;
            $product->organization_id = $actor->organizationId();
            $product->is_active = true;
            $product->created_by = (int) $actor->getAuthIdentifier();
            $this->apply($product, $data);
            $product->save();

            $this->audit->record('product.created', 'products', $product, [], $product->only([
                'part_number', 'description', 'details', 'category_id', 'unit_of_measure_id', 'barcode', 'is_active',
            ]));

            return $product;
        });
    }

    public function update(Product $product, ProductData $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $this->apply($product, $data);
            $product->save();

            $this->audit->recordUpdate('product.updated', 'products', $product);

            return $product;
        });
    }

    public function setActive(Product $product, bool $active): Product
    {
        return DB::transaction(function () use ($product, $active): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);

            if ($product->is_active === $active) {
                throw new BusinessRuleViolation(
                    $active ? 'The product is already active.' : 'The product is already inactive.',
                    'INVALID_STATE_TRANSITION',
                );
            }

            $product->is_active = $active;
            $product->save();
            $this->audit->recordUpdate($active ? 'product.activated' : 'product.deactivated', 'products', $product);

            return $product;
        });
    }

    private function apply(Product $product, ProductData $data): void
    {
        $normalized = Product::normalizePartNumber($data->partNumber);
        if ($normalized === '') {
            throw ValidationException::withMessages(['part_number' => 'The part number must contain letters or digits.']);
        }

        $duplicate = Product::query()
            ->where('organization_id', $product->organization_id)
            ->where('part_number_normalized', $normalized)
            ->when($product->exists, fn ($query) => $query->whereKeyNot($product->id))
            ->first(['part_number', 'description']);

        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                'part_number' => "This part number is already registered as {$duplicate->part_number} ({$duplicate->description}).",
            ]);
        }

        $product->fill([
            'part_number' => $data->partNumber,
            'description' => $data->description,
            'details' => $data->details,
            'barcode' => $data->barcode,
        ]);
        $product->part_number_normalized = $normalized;
        $product->unit_of_measure_id = $this->resolveUnit($product, $data->unitUlid);
        if ($product->exists && $product->isDirty('unit_of_measure_id')) {
            // Recorded stock is kept in the old unit; changing it would change its meaning.
            $this->stockGuard->assertUnitChangeAllowed($product);
        }
        $product->category_id = $this->resolveCategory($product, $data->categoryUlid);
    }

    private function resolveUnit(Product $product, string $ulid): int
    {
        $unit = UnitOfMeasure::query()->where('organization_id', $product->organization_id)->where('ulid', $ulid)->first();

        if ($unit === null) {
            throw ValidationException::withMessages(['unit_of_measure_id' => 'The selected unit does not exist.']);
        }
        if (! $unit->is_active && $unit->id !== $product->getOriginal('unit_of_measure_id')) {
            throw ValidationException::withMessages(['unit_of_measure_id' => 'The selected unit is inactive.']);
        }

        return $unit->id;
    }

    private function resolveCategory(Product $product, ?string $ulid): ?int
    {
        if ($ulid === null || $ulid === '') {
            return null;
        }

        $category = ProductCategory::query()->where('organization_id', $product->organization_id)->where('ulid', $ulid)->first();

        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => 'The selected category does not exist.']);
        }
        if (! $category->is_active && $category->id !== $product->getOriginal('category_id')) {
            throw ValidationException::withMessages(['category_id' => 'The selected category is inactive.']);
        }

        return $category->id;
    }
}
