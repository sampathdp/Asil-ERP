<?php

namespace App\Modules\Imports\Models;

use App\Modules\Imports\Enums\RateStatus;
use App\Modules\Imports\Enums\RateType;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only exchange-rate history. Only the approval decision may change a
 * row (status, approver, reason); the rate itself never changes, so every
 * snapshot copied from it stays explainable.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $currency_code
 * @property string $base_currency_code
 * @property string $rate base units per one foreign unit
 * @property Carbon $effective_date
 * @property RateType $rate_type
 * @property string $source
 * @property string|null $reference
 * @property RateStatus $status
 * @property string|null $status_reason
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon $created_at
 */
class ImportExchangeRate extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (self $rate): void {
            foreach (['rate', 'currency_code', 'base_currency_code', 'effective_date', 'rate_type', 'source', 'reference', 'organization_id'] as $field) {
                if ($rate->isDirty($field)) {
                    throw new LogicException('An exchange rate is never edited; record a new one.');
                }
            }
        });
        static::deleting(fn () => throw new LogicException('Exchange rates are never deleted.'));
    }

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'rate_type' => RateType::class,
            'status' => RateStatus::class,
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function approver(): BelongsTo
    {
        return $this->userRelation('approved_by');
    }
}
