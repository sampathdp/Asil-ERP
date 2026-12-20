<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Purchasing\Enums\RevisionStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $purchase_order_id
 * @property int $revision_no
 * @property RevisionStatus $status
 * @property string $reason
 * @property array<string, mixed> $proposed
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property int|null $requested_by
 * @property Carbon $requested_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_reason
 */
class PurchaseOrderRevision extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => RevisionStatus::class,
            'proposed' => 'array',
            'before' => 'array',
            'after' => 'array',
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function requester(): BelongsTo
    {
        return $this->userRelation('requested_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function decider(): BelongsTo
    {
        return $this->userRelation('decided_by');
    }
}
