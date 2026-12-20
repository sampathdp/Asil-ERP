<?php

namespace App\Modules\Suppliers\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Enums\SupplierStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One lifecycle action (submit, approve, reject, ...). Append-only.
 *
 * @property int $id
 * @property string $ulid
 * @property int $supplier_id
 * @property string $action
 * @property SupplierStatus|null $from_status
 * @property SupplierStatus $to_status
 * @property string|null $reason
 * @property int|null $performed_by
 * @property Carbon $created_at
 * @property-read Model|null $performer
 */
class SupplierStatusHistory extends Model
{
    use HasPublicUlid;

    public const UPDATED_AT = null;

    protected $table = 'supplier_status_history';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Supplier status history is append-only.'));
        static::deleting(fn () => throw new LogicException('Supplier status history is append-only.'));
    }

    protected function casts(): array
    {
        return [
            'from_status' => SupplierStatus::class,
            'to_status' => SupplierStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function performer(): BelongsTo
    {
        /** @var class-string<Model> $model */
        $model = config('auth.providers.users.model');

        return $this->belongsTo($model, 'performed_by');
    }
}
