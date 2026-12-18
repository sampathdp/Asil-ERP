<?php

namespace App\Modules\Products\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Products\Contracts\ProductStockGuard;
use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Support\Facades\DB;

final class SaveUnitOfMeasure
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProductStockGuard $stockGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(int $organizationId, array $validated): UnitOfMeasure
    {
        return DB::transaction(function () use ($organizationId, $validated): UnitOfMeasure {
            $unit = new UnitOfMeasure($this->attributes($validated));
            $unit->organization_id = $organizationId;
            $unit->save();

            $this->audit->record('unit_of_measure.created', 'products', $unit, [], $unit->only(['code', 'name', 'allows_decimal', 'is_active']));

            return $unit;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function update(UnitOfMeasure $unit, array $validated): UnitOfMeasure
    {
        return DB::transaction(function () use ($unit, $validated): UnitOfMeasure {
            $unit = UnitOfMeasure::query()->lockForUpdate()->findOrFail($unit->id);
            $unit->fill($this->attributes($validated));
            if ($unit->isDirty('allows_decimal')) {
                $this->stockGuard->assertDecimalRuleChangeAllowed($unit);
            }
            $unit->save();

            $this->audit->recordUpdate('unit_of_measure.updated', 'products', $unit);

            return $unit;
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
            'allows_decimal' => (bool) ($validated['allows_decimal'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ];
    }
}
