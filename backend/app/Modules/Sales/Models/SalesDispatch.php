<?php

namespace App\Modules\Sales\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Sales\Enums\DispatchStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property string $number
 * @property int $sales_order_id
 * @property int $customer_id
 * @property int|null $sales_representative_id
 * @property int $warehouse_id
 * @property Carbon $dispatch_date
 * @property string|null $transport_method
 * @property string|null $vehicle_number
 * @property string|null $driver_name
 * @property string|null $delivery_address
 * @property string|null $delivery_reference
 * @property string|null $notes
 * @property DispatchStatus $status
 * @property string|null $status_reason
 * @property int|null $stock_posting_id
 * @property int|null $reversal_posting_id
 * @property int|null $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon $created_at
 */
class SalesDispatch extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => DispatchStatus::class, 'dispatch_date' => 'date', 'posted_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<StockPosting, $this> */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'stock_posting_id');
    }

    /** @return HasMany<SalesDispatchItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesDispatchItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function poster(): BelongsTo
    {
        return $this->userRelation('posted_by');
    }
}
