<?php

namespace App\Modules\Imports\Models;

use App\Modules\Imports\Enums\AllocationMethod;
use App\Modules\Imports\Enums\CapitalizationClass;
use App\Modules\Imports\Enums\CostGroup;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $code
 * @property string $name
 * @property CostGroup $cost_group
 * @property CapitalizationClass $capitalization_class
 * @property AllocationMethod $default_allocation_method
 * @property bool $is_active
 * @property bool $is_system
 */
class ImportCostCategory extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cost_group' => CostGroup::class,
            'capitalization_class' => CapitalizationClass::class,
            'default_allocation_method' => AllocationMethod::class,
            'is_active' => 'boolean',
            'is_system' => 'boolean',
        ];
    }
}
