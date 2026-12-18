<?php

namespace App\Modules\Warehouses\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Enums\OpeningStockStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $warehouse_id
 * @property Carbon $as_of_date
 * @property OpeningStockStatus $status
 * @property string|null $notes
 * @property int|null $prepared_by
 * @property int|null $submitted_by
 * @property Carbon|null $submitted_at
 * @property string|null $reference_number
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $stock_posting_id
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property string|null $reversal_reason
 * @property int|null $reversal_posting_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Warehouse $warehouse
 * @property-read Model|null $preparer
 * @property-read Model|null $submitter
 * @property-read Model|null $poster
 * @property-read Model|null $reverser
 */
class OpeningStockBatch extends Model
{
    use HasPublicUlid;

    protected $fillable = ['as_of_date', 'notes'];

    protected function casts(): array
    {
        return [
            'as_of_date' => 'date',
            'status' => OpeningStockStatus::class,
            'submitted_at' => 'datetime',
            'posted_at' => 'datetime',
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
     * @return HasMany<OpeningStockLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(OpeningStockLine::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function preparer(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'prepared_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function submitter(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'submitted_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function poster(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'posted_by');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function reverser(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'reversed_by');
    }
}
