<?php

namespace Database\Seeders;

use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\UnitOfMeasure;
use Illuminate\Database\Seeder;

/**
 * Common units of measure for every organisation. Idempotent: existing units
 * (and administrator edits to them) are left untouched.
 */
class UnitsOfMeasureSeeder extends Seeder
{
    /** code => [name, allows decimal quantities] */
    private const UNITS = [
        'PCS' => ['Piece', false],
        'SET' => ['Set', false],
        'PAIR' => ['Pair', false],
        'BOX' => ['Box', false],
        'KG' => ['Kilogram', true],
        'L' => ['Litre', true],
        'M' => ['Metre', true],
    ];

    public function run(): void
    {
        foreach (Organization::query()->pluck('id') as $organizationId) {
            foreach (self::UNITS as $code => [$name, $allowsDecimal]) {
                $unit = UnitOfMeasure::query()->firstOrNew(['organization_id' => $organizationId, 'code' => $code]);
                if (! $unit->exists) {
                    $unit->fill(['code' => $code, 'name' => $name, 'allows_decimal' => $allowsDecimal, 'is_active' => true]);
                    $unit->organization_id = $organizationId;
                    $unit->save();
                }
            }
        }
    }
}
