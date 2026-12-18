<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $number
 * @property int $source_warehouse_id
 * @property int $destination_warehouse_id
 * @property Carbon $transaction_date
 * @property string|null $notes
 * @property StockTransferStatus $status
 * @property string|null $status_reason
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property int|null $rejected_by
 * @property Carbon|null $rejected_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property int|null $dispatched_by
 * @property Carbon|null $dispatched_at
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property Carbon|null $completed_at
 * @property int|null $dispatch_posting_id
 * @property int|null $loss_posting_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Warehouse $sourceWarehouse
 * @property-read Warehouse $destinationWarehouse
 * @property-read Collection<int, StockTransferLine> $lines
 * @property-read Collection<int, StockTransferReceipt> $receipts
 * @property-read StockPosting|null $dispatchPosting
 * @property-read StockPosting|null $lossPosting
 */
class StockTransfer extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $fillable = ['transaction_date', 'notes'];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'status' => StockTransferStatus::class,
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'closed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    /**
     * @return HasMany<StockTransferLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferLine::class);
    }

    /**
     * @return HasMany<StockTransferReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(StockTransferReceipt::class);
    }

    /**
     * @return BelongsTo<StockPosting, $this>
     */
    public function dispatchPosting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'dispatch_posting_id');
    }

    /**
     * @return BelongsTo<StockPosting, $this>
     */
    public function lossPosting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'loss_posting_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->userRelation('approved_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function dispatcher(): BelongsTo
    {
        return $this->userRelation('dispatched_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->userRelation('closed_by');
    }
}
