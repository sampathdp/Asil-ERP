<?php

namespace App\Modules\Sales\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Sales\Enums\PickStatus;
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
 * @property int $warehouse_id
 * @property int|null $sales_representative_id
 * @property PickStatus $status
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $picked_by
 * @property Carbon|null $picked_at
 * @property Carbon $created_at
 */
class SalesPick extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => PickStatus::class, 'picked_at' => 'datetime'];
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return HasMany<SalesPickItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesPickItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Model, $this> */
    public function picker(): BelongsTo
    {
        return $this->userRelation('picked_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }
}
