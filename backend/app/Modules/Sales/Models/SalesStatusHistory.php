<?php

namespace App\Modules\Sales\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only history of sales document actions. */
class SalesStatusHistory extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    public const UPDATED_AT = null;

    protected $table = 'sales_status_history';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Sales history is append-only.'));
        static::deleting(fn () => throw new LogicException('Sales history is append-only.'));
    }

    /** @return BelongsTo<Model, $this> */
    public function actor(): BelongsTo
    {
        return $this->userRelation('actor_id');
    }
}
