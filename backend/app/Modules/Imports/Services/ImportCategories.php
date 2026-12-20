<?php

namespace App\Modules\Imports\Services;

use App\Modules\Imports\Enums\AllocationMethod;
use App\Modules\Imports\Enums\CapitalizationClass;
use App\Modules\Imports\Enums\CostGroup;
use App\Modules\Imports\Models\ImportCostCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cost categories are data, not code: an administrator adds one without a
 * deployment. The defaults below are only a starting set created on first
 * use for any organisation; their classification is a REVIEWABLE default
 * (ADR-050), not a statement of what the tax rules require. Customs duty and
 * levies are seeded as non-recoverable, VAT as recoverable: confirm both with
 * the accountants before relying on them.
 */
final class ImportCategories
{
    /** @return list<array{code: string, name: string, group: CostGroup, class: CapitalizationClass, method: AllocationMethod}> */
    public static function defaults(): array
    {
        $c = CapitalizationClass::class;

        return [
            ['code' => 'INTL_FREIGHT', 'name' => 'International freight', 'group' => CostGroup::Freight, 'class' => $c::Capitalized, 'method' => AllocationMethod::Weight],
            ['code' => 'LOCAL_TRANSPORT', 'name' => 'Local transport', 'group' => CostGroup::Freight, 'class' => $c::Capitalized, 'method' => AllocationMethod::Weight],
            ['code' => 'CONTAINER', 'name' => 'Container charges', 'group' => CostGroup::Freight, 'class' => $c::Capitalized, 'method' => AllocationMethod::Volume],
            ['code' => 'PORT', 'name' => 'Port charges', 'group' => CostGroup::Handling, 'class' => $c::Capitalized, 'method' => AllocationMethod::Value],
            ['code' => 'SHIPPING_AGENT', 'name' => 'Shipping agent charges', 'group' => CostGroup::Handling, 'class' => $c::Capitalized, 'method' => AllocationMethod::Equal],
            ['code' => 'HANDLING', 'name' => 'Handling charges', 'group' => CostGroup::Handling, 'class' => $c::Capitalized, 'method' => AllocationMethod::Quantity],
            ['code' => 'DOCUMENTATION', 'name' => 'Documentation charges', 'group' => CostGroup::Handling, 'class' => $c::Capitalized, 'method' => AllocationMethod::Equal],
            ['code' => 'CUSTOMS_DUTY', 'name' => 'Customs duty', 'group' => CostGroup::Customs, 'class' => $c::NonRecoverableTax, 'method' => AllocationMethod::Value],
            ['code' => 'IMPORT_DUTY', 'name' => 'Import duty', 'group' => CostGroup::Customs, 'class' => $c::NonRecoverableTax, 'method' => AllocationMethod::Value],
            ['code' => 'VAT', 'name' => 'VAT (import)', 'group' => CostGroup::Customs, 'class' => $c::RecoverableTax, 'method' => AllocationMethod::Value],
            ['code' => 'LEVY', 'name' => 'Levies (CESS, PAL and similar)', 'group' => CostGroup::Customs, 'class' => $c::NonRecoverableTax, 'method' => AllocationMethod::Value],
            ['code' => 'CLEARANCE', 'name' => 'Customs clearance charges', 'group' => CostGroup::Handling, 'class' => $c::Capitalized, 'method' => AllocationMethod::Equal],
            ['code' => 'BROKER', 'name' => 'Customs broker charges', 'group' => CostGroup::Handling, 'class' => $c::Capitalized, 'method' => AllocationMethod::Equal],
            ['code' => 'GOV_OTHER', 'name' => 'Other government charges', 'group' => CostGroup::Customs, 'class' => $c::NonRecoverableTax, 'method' => AllocationMethod::Value],
            ['code' => 'INSURANCE', 'name' => 'Insurance', 'group' => CostGroup::Insurance, 'class' => $c::Capitalized, 'method' => AllocationMethod::Value],
            ['code' => 'INSPECTION', 'name' => 'Inspection', 'group' => CostGroup::Other, 'class' => $c::Capitalized, 'method' => AllocationMethod::Value],
            ['code' => 'STORAGE', 'name' => 'Storage', 'group' => CostGroup::Other, 'class' => $c::Expense, 'method' => AllocationMethod::Equal],
            ['code' => 'DEMURRAGE', 'name' => 'Demurrage', 'group' => CostGroup::Other, 'class' => $c::Expense, 'method' => AllocationMethod::Equal],
            ['code' => 'BANK', 'name' => 'Bank charges', 'group' => CostGroup::Other, 'class' => $c::Financial, 'method' => AllocationMethod::Value],
            ['code' => 'MISC', 'name' => 'Miscellaneous', 'group' => CostGroup::Other, 'class' => $c::Expense, 'method' => AllocationMethod::Equal],
        ];
    }

    /** Creates the starting categories for an organisation that has none (idempotent, race-safe). */
    public function ensureDefaults(int $organizationId): void
    {
        if (ImportCostCategory::query()->where('organization_id', $organizationId)->exists()) {
            return;
        }

        foreach (self::defaults() as $row) {
            DB::table('import_cost_categories')->insertOrIgnore([
                'ulid' => (string) Str::ulid(),
                'organization_id' => $organizationId,
                'code' => $row['code'],
                'name' => $row['name'],
                'cost_group' => $row['group']->value,
                'capitalization_class' => $row['class']->value,
                'default_allocation_method' => $row['method']->value,
                'is_active' => true,
                'is_system' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
