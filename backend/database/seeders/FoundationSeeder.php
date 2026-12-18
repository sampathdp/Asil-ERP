<?php

namespace Database\Seeders;

use App\Modules\Organization\Enums\BranchType;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use Illuminate\Database\Seeder;

/**
 * Reference data required in every environment, including production:
 * the organization, its head office and document numbering series.
 * Idempotent: safe to run repeatedly; never overwrites edited values.
 */
class FoundationSeeder extends Seeder
{
    public function run(): void
    {
        $organization = Organization::query()->firstOrCreate(
            ['code' => (string) config('erp.seed.organization_code')],
            [
                'name' => (string) config('erp.seed.organization_name'),
                'legal_name' => (string) config('erp.seed.organization_name'),
                'base_currency' => 'LKR',
                'timezone' => 'Asia/Colombo',
                'country_code' => 'LK',
                'is_active' => true,
            ],
        );

        if (! Branch::query()->where('organization_id', $organization->id)->where('type', BranchType::HeadOffice)->exists()) {
            $branch = new Branch(['code' => 'HO', 'name' => 'Head Office', 'type' => BranchType::HeadOffice, 'is_active' => true]);
            $branch->organization()->associate($organization);
            $branch->save();
        }

        foreach (DocumentType::cases() as $type) {
            $sequence = DocumentSequence::query()->firstOrNew([
                'organization_id' => $organization->id,
                'document_type' => $type,
            ]);

            if (! $sequence->exists) {
                $sequence->fill(['name' => $type->label(), 'is_active' => true, ...$type->defaults()]);
                $sequence->organization_id = $organization->id;
                $sequence->save();
            }
        }

        $this->call([UnitsOfMeasureSeeder::class, RolesAndPermissionsSeeder::class]);
    }
}
