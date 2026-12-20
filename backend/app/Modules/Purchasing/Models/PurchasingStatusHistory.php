<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only history of purchasing document actions (approval history).
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $document_type
 * @property int $document_id
 * @property string $action
 * @property string|null $from_status
 * @property string|null $to_status
 * @property string|null $reason
 * @property int|null $actor_id
 * @property Carbon $created_at
 */
class PurchasingStatusHistory extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    public const UPDATED_AT = null;

    protected $table = 'purchasing_status_history';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Purchasing history is append-only.'));
        static::deleting(fn () => throw new LogicException('Purchasing history is append-only.'));
    }

    /** @return BelongsTo<Model, $this> */
    public function actor(): BelongsTo
    {
        return $this->userRelation('actor_id');
    }
}
