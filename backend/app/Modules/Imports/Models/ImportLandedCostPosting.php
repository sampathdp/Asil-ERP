<?php

namespace App\Modules\Imports\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only record of a landed-cost posting or its reversal.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $import_landed_cost_calculation_id
 * @property string $kind post|reversal
 * @property string $number
 * @property int|null $stock_posting_id
 * @property string $total_value
 * @property string $unabsorbed_value
 * @property string|null $reason
 * @property int|null $posted_by
 * @property Carbon $created_at
 * @property-read StockPosting|null $posting
 */
class ImportLandedCostPosting extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Landed-cost postings are append-only.'));
        static::deleting(fn () => throw new LogicException('Landed-cost postings are append-only.'));
    }

    /** @return BelongsTo<StockPosting, $this> */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(StockPosting::class, 'stock_posting_id');
    }

    /** @return BelongsTo<ImportLandedCostCalculation, $this> */
    public function calculation(): BelongsTo
    {
        return $this->belongsTo(ImportLandedCostCalculation::class, 'import_landed_cost_calculation_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function poster(): BelongsTo
    {
        return $this->userRelation('posted_by');
    }
}
