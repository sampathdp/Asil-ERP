<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Models\Concerns\AppendOnly;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Organization\Models\Branch;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of the stock ledger. Quantities and values are DECIMAL(19,4)
 * strings; the value is fixed at posting time and never recalculated.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $branch_id
 * @property int $stock_posting_id
 * @property int $product_id
 * @property int $warehouse_id
 * @property int|null $warehouse_location_id
 * @property int $unit_of_measure_id
 * @property MovementType $movement_type
 * @property string $quantity_in
 * @property string $quantity_out
 * @property string $unit_cost
 * @property string $total_value
 * @property string $currency_code
 * @property string|null $balance_quantity_after
 * @property string $pool_quantity_after
 * @property string $pool_value_after
 * @property int|null $reverses_movement_id
 * @property string|null $source_line_ulid
 * @property string $reference_number
 * @property Carbon $transaction_date
 * @property int $posted_by
 * @property Carbon $posted_at
 * @property Carbon $created_at
 * @property-read StockPosting $posting
 * @property-read Product $product
 * @property-read Warehouse $warehouse
 * @property-read WarehouseLocation|null $location
 * @property-read UnitOfMeasure $unit
 * @property-read Branch $branch
 * @property-read Model|null $poster
 * @property-read StockMovement|null $reverses
 */
class StockMovement extends Model
{
    use AppendOnly;
    use HasPublicUlid;
    use ReferencesUsers;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'movement_type' => MovementType::class,
            'transaction_date' => 'date',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StockPosting, $this>
     */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'stock_posting_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'warehouse_location_id');
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_of_measure_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->userRelation('posted_by');
    }

    /**
     * @return BelongsTo<StockMovement, $this>
     */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }
}
