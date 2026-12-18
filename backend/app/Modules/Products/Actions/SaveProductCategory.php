<?php

namespace App\Modules\Products\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\ProductCategory;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Categories form a tree. Tree changes are serialised per organisation (lock
 * on the organisation row) so two concurrent moves cannot create a cycle.
 */
final class SaveProductCategory
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(int $organizationId, array $validated): ProductCategory
    {
        return DB::transaction(function () use ($organizationId, $validated): ProductCategory {
            Organization::query()->whereKey($organizationId)->lockForUpdate()->first();

            $category = new ProductCategory($this->attributes($validated));
            $category->organization_id = $organizationId;
            $category->parent_id = $this->resolveParent($category, $validated['parent_id'] ?? null);
            $category->save();

            $this->audit->record('product_category.created', 'products', $category, [], $category->only([
                'code', 'name', 'description', 'parent_id', 'is_active',
            ]));

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(ProductCategory $category, array $validated): ProductCategory
    {
        return DB::transaction(function () use ($category, $validated): ProductCategory {
            Organization::query()->whereKey($category->organization_id)->lockForUpdate()->first();
            $category = ProductCategory::query()->lockForUpdate()->findOrFail($category->id);

            $category->fill($this->attributes($validated));
            $category->parent_id = $this->resolveParent($category, $validated['parent_id'] ?? null);
            $category->save();

            $this->audit->recordUpdate('product_category.updated', 'products', $category);

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        return [
            'code' => $validated['code'],
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ];
    }

    private function resolveParent(ProductCategory $category, ?string $parentUlid): ?int
    {
        if ($parentUlid === null || $parentUlid === '') {
            return null;
        }

        $parent = ProductCategory::query()
            ->where('organization_id', $category->organization_id)
            ->where('ulid', $parentUlid)
            ->first();

        if ($parent === null) {
            throw ValidationException::withMessages(['parent_id' => 'The selected parent category does not exist.']);
        }

        // Walk up from the new parent: reaching this category means a cycle.
        if ($category->exists) {
            $cursor = $parent;
            while ($cursor !== null) {
                if ($cursor->id === $category->id) {
                    throw new BusinessRuleViolation(
                        'A category cannot be placed under itself or one of its sub-categories.',
                        'CATEGORY_CYCLE',
                        ['parent_id' => ['Choose a parent outside this category\'s branch.']],
                    );
                }
                $cursor = $cursor->parent_id === null ? null : ProductCategory::query()->find($cursor->parent_id);
            }
        }

        return $parent->id;
    }
}
