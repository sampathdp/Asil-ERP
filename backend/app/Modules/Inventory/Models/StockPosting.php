<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\Concerns\AppendOnly;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One posting event: the atomic unit of the stock ledger. Append-only.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property PostingType $posting_type
 * @property string $source_type
 * @property int $source_id
 * @property string $source_ulid
 * @property string $reference_number
 * @property Carbon $transaction_date
 * @property int $posted_by
 * @property Carbon $posted_at
 * @property int|null $reverses_posting_id
 * @property string|null $notes
 * @property Carbon $created_at
 * @property-read Warehouse $warehouse
 * @property-read Branch $branch
 * @property-read Model|null $poster
 * @property-read StockPosting|null $reverses
 * @property-read StockPosting|null $reversal
 * @property-read Collection<int, StockMovement> $movements
 */
class StockPosting extends Model
{
    use AppendOnly;
    use HasPublicUlid;
    use ReferencesUsers;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'posting_type' => PostingType::class,
            'transaction_date' => 'date',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<StockMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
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
     * @return BelongsTo<StockPosting, $this>
     */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_posting_id');
    }

    /**
     * @return HasOne<StockPosting, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_posting_id');
    }
}
