<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Database\Eloquent\Collection;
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
 * @property int $supplier_id
 * @property int $purchase_order_id
 * @property int $order_revision_no
 * @property int $warehouse_id
 * @property int|null $warehouse_location_id
 * @property string|null $delivery_note_reference
 * @property Carbon $received_date
 * @property int|null $received_by
 * @property string|null $notes
 * @property GoodsReceiptStatus $status
 * @property string|null $status_reason
 * @property int|null $stock_posting_id
 * @property int|null $reversal_posting_id
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read PurchaseOrder $order
 * @property-read Supplier $supplier
 * @property-read Warehouse $warehouse
 * @property-read Collection<int, GoodsReceivedNoteLine> $lines
 */
class GoodsReceivedNote extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => GoodsReceiptStatus::class,
            'received_date' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<WarehouseLocation, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'warehouse_location_id');
    }

    /** @return BelongsTo<StockPosting, $this> */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'stock_posting_id');
    }

    /** @return BelongsTo<StockPosting, $this> */
    public function reversalPosting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'reversal_posting_id');
    }

    /** @return HasMany<GoodsReceivedNoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(GoodsReceivedNoteLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function receiver(): BelongsTo
    {
        return $this->userRelation('received_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function approver(): BelongsTo
    {
        return $this->userRelation('approved_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function poster(): BelongsTo
    {
        return $this->userRelation('posted_by');
    }
}
