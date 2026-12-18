<?php

namespace App\Modules\Customers\Models;

use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One step in a customer's representative history. Append-only: rows are
 * never updated or deleted.
 *
 * @property int $id
 * @property string $ulid
 * @property int $customer_id
 * @property int|null $from_sales_representative_id
 * @property int|null $to_sales_representative_id
 * @property string $reason
 * @property int|null $assigned_by
 * @property Carbon $created_at
 * @property-read SalesRepresentative|null $fromRepresentative
 * @property-read SalesRepresentative|null $toRepresentative
 * @property-read Model|null $assigner
 */
class CustomerRepresentativeAssignment extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Representative assignments are append-only.'));
        static::deleting(fn () => throw new LogicException('Representative assignments are append-only.'));
    }

    /**
     * @return BelongsTo<SalesRepresentative, $this>
     */
    public function fromRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'from_sales_representative_id');
    }

    /**
     * @return BelongsTo<SalesRepresentative, $this>
     */
    public function toRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'to_sales_representative_id');
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function assigner(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'assigned_by');
    }
}
