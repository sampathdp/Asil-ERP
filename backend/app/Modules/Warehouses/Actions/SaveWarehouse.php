<?php

namespace App\Modules\Warehouses\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Warehouses\Contracts\WarehouseStockGuard;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Warehouses belong to a branch of the same organisation. A newly chosen
 * branch must be active.
 */
final class SaveWarehouse
{
    private const AUDITED = ['code', 'name', 'branch_id', 'phone', 'address_line1', 'address_line2', 'city', 'district', 'notes', 'is_active'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WarehouseStockGuard $stockGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(int $organizationId, array $validated): Warehouse
    {
        return DB::transaction(function () use ($organizationId, $validated): Warehouse {
            $warehouse = new Warehouse(Arr::except($validated, ['branch_id']));
            $warehouse->organization_id = $organizationId;
            $warehouse->is_active = true;
            $warehouse->branch_id = $this->resolveBranch($warehouse, (string) $validated['branch_id']);
            $warehouse->save();

            $this->audit->record('warehouse.created', 'warehouses', $warehouse, [], $warehouse->only(self::AUDITED));

            return $warehouse;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(Warehouse $warehouse, array $validated): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $validated): Warehouse {
            $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($warehouse->id);
            $warehouse->fill(Arr::except($validated, ['branch_id']));
            $warehouse->branch_id = $this->resolveBranch($warehouse, (string) $validated['branch_id']);
            if ($warehouse->isDirty('branch_id')) {
                $this->stockGuard->assertBranchChangeAllowed($warehouse);
            }
            $warehouse->save();

            $this->audit->recordUpdate('warehouse.updated', 'warehouses', $warehouse);

            return $warehouse;
        });
    }

    public function setActive(Warehouse $warehouse, bool $active): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $active): Warehouse {
            $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($warehouse->id);

            if ($warehouse->is_active === $active) {
                throw new BusinessRuleViolation(
                    $active ? 'The warehouse is already active.' : 'The warehouse is already inactive.',
                    'INVALID_STATE_TRANSITION',
                );
            }

            if (! $active) {
                $this->stockGuard->assertCanDeactivateWarehouse($warehouse);
            }

            $warehouse->is_active = $active;
            $warehouse->save();
            $this->audit->recordUpdate($active ? 'warehouse.activated' : 'warehouse.deactivated', 'warehouses', $warehouse);

            return $warehouse;
        });
    }

    private function resolveBranch(Warehouse $warehouse, string $branchUlid): int
    {
        $branch = Branch::query()
            ->where('organization_id', $warehouse->organization_id)
            ->where('ulid', $branchUlid)
            ->first();

        if ($branch === null) {
            throw ValidationException::withMessages(['branch_id' => 'The selected branch does not exist.']);
        }
        if (! $branch->is_active && $branch->id !== $warehouse->getOriginal('branch_id')) {
            throw ValidationException::withMessages(['branch_id' => 'The selected branch is inactive.']);
        }

        return $branch->id;
    }
}
