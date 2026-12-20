<?php

namespace App\Modules\CustomerReturns\Models;

use App\Modules\CustomerReturns\Enums\Disposition;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $customer_return_item_id
 * @property Disposition $disposition
 * @property string $quantity
 * @property int|null $warehouse_location_id
 * @property string|null $unit_cost
 * @property string|null $total_value
 * @property int|null $stock_movement_id
 */
class CustomerReturnDisposition extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['disposition' => Disposition::class];
    }

    /** @return BelongsTo<CustomerReturnItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CustomerReturnItem::class, 'customer_return_item_id');
    }

    /** @return BelongsTo<WarehouseLocation, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'warehouse_location_id');
    }
}
