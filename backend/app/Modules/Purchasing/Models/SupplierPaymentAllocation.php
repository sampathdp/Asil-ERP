<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $supplier_payment_id
 * @property int $supplier_invoice_id
 * @property string $amount
 * @property string $status planned | applied | released
 * @property int|null $allocated_by
 * @property Carbon|null $applied_at
 * @property Carbon|null $released_at
 * @property string|null $release_reason
 */
class SupplierPaymentAllocation extends Model
{
    use HasPublicUlid;

    public const PLANNED = 'planned';

    public const APPLIED = 'applied';

    public const RELEASED = 'released';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Allocations are never deleted; release them.'));
    }

    protected function casts(): array
    {
        return ['applied_at' => 'datetime', 'released_at' => 'datetime'];
    }

    /** @return BelongsTo<SupplierPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(SupplierPayment::class, 'supplier_payment_id');
    }

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }
}
