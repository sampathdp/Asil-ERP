<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\Enums\StockAdjustmentStatus;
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
 * @property int $warehouse_id
 * @property string $number
 * @property Carbon $transaction_date
 * @property AdjustmentReason $reason
 * @property string|null $notes
 * @property StockAdjustmentStatus $status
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
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property int|null $stock_posting_id
 * @property int|null $reversal_posting_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Warehouse $warehouse
 * @property-read Collection<int, StockAdjustmentLine> $lines
 * @property-read StockPosting|null $posting
 * @property-read StockPosting|null $reversalPosting
 */
class StockAdjustment extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $fillable = ['transaction_date', 'reason', 'notes'];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'reason' => AdjustmentReason::class,
            'status' => StockAdjustmentStatus::class,
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return HasMany<StockAdjustmentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockAdjustmentLine::class);
    }

    /**
     * @return BelongsTo<StockPosting, $this>
     */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'stock_posting_id');
    }

    /**
     * @return BelongsTo<StockPosting, $this>
     */
    public function reversalPosting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'reversal_posting_id');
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
    public function submitter(): BelongsTo
    {
        return $this->userRelation('submitted_by');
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
    public function rejecter(): BelongsTo
    {
        return $this->userRelation('rejected_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function reverser(): BelongsTo
    {
        return $this->userRelation('reversed_by');
    }
}
