<?php

namespace App\Modules\Warehouses\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Warehouses\Contracts\WarehouseStockGuard;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock locations form a tree inside one warehouse. Changes are serialised
 * per warehouse (lock on the warehouse row) so concurrent moves cannot create
 * a cycle.
 */
final class SaveWarehouseLocation
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WarehouseStockGuard $stockGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(Warehouse $warehouse, array $validated): WarehouseLocation
    {
        return DB::transaction(function () use ($warehouse, $validated): WarehouseLocation {
            Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->first();

            $location = new WarehouseLocation($this->attributes($validated));
            $location->warehouse_id = $warehouse->id;
            $location->parent_id = $this->resolveParent($location, $validated['parent_id'] ?? null);
            $location->save();

            $this->audit->record('warehouse_location.created', 'warehouses', $location, [], [
                ...$location->only(['code', 'name', 'parent_id', 'is_active']),
                'type' => $location->type->value,
                'warehouse' => $warehouse->code,
            ]);

            return $location;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(WarehouseLocation $location, array $validated): WarehouseLocation
    {
        return DB::transaction(function () use ($location, $validated): WarehouseLocation {
            Warehouse::query()->whereKey($location->warehouse_id)->lockForUpdate()->first();
            $location = WarehouseLocation::query()->lockForUpdate()->findOrFail($location->id);

            $location->fill($this->attributes($validated));
            $location->parent_id = $this->resolveParent($location, $validated['parent_id'] ?? null);
            if ($location->isDirty('is_saleable')) {
                $this->stockGuard->assertCanChangeSaleability($location);
            }
            if ($location->isDirty('is_active') && ! $location->is_active) {
                $this->stockGuard->assertCanDeactivateLocation($location);
            }
            $location->save();

            $this->audit->recordUpdate('warehouse_location.updated', 'warehouses', $location);

            return $location;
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
            'type' => $validated['type'],
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'is_saleable' => (bool) ($validated['is_saleable'] ?? true),
        ];
    }

    private function resolveParent(WarehouseLocation $location, ?string $parentUlid): ?int
    {
        if ($parentUlid === null || $parentUlid === '') {
            return null;
        }

        $parent = WarehouseLocation::query()
            ->where('warehouse_id', $location->warehouse_id)
            ->where('ulid', $parentUlid)
            ->first();

        if ($parent === null) {
            throw ValidationException::withMessages(['parent_id' => 'The parent location must belong to the same warehouse.']);
        }

        if ($location->exists) {
            $cursor = $parent;
            while ($cursor !== null) {
                if ($cursor->id === $location->id) {
                    throw new BusinessRuleViolation(
                        'A location cannot be placed inside itself or one of its sub-locations.',
                        'LOCATION_CYCLE',
                        ['parent_id' => ['Choose a parent outside this location.']],
                    );
                }
                $cursor = $cursor->parent_id === null ? null : WarehouseLocation::query()->find($cursor->parent_id);
            }
        }

        return $parent->id;
    }
}
