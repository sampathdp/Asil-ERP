<?php

namespace App\Modules\Imports\Models;

use App\Modules\Imports\Enums\AllocationMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $import_landed_cost_calculation_id
 * @property int $import_shipment_cost_id
 * @property int $import_shipment_item_id
 * @property AllocationMethod $method
 * @property string $basis_value
 * @property string $amount
 * @property string $rounding_adjustment
 * @property bool $capitalized
 * @property-read ImportShipmentCost $cost
 * @property-read ImportShipmentItem $item
 */
class ImportCostAllocation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['method' => AllocationMethod::class, 'capitalized' => 'boolean'];
    }

    /** @return BelongsTo<ImportShipmentCost, $this> */
    public function cost(): BelongsTo
    {
        return $this->belongsTo(ImportShipmentCost::class, 'import_shipment_cost_id');
    }

    /** @return BelongsTo<ImportShipmentItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ImportShipmentItem::class, 'import_shipment_item_id');
    }
}
