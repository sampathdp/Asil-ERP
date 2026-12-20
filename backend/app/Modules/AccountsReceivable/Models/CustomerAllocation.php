<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $customer_id
 * @property int|null $customer_payment_id
 * @property int|null $customer_credit_posting_id
 * @property int $invoice_receivable_id
 * @property string $amount
 * @property string $status
 * @property Carbon|null $applied_at
 * @property Carbon|null $released_at
 */
class CustomerAllocation extends Model
{
    use HasPublicUlid;

    public const PLANNED = 'planned';

    public const APPLIED = 'applied';

    public const RELEASED = 'released';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['applied_at' => 'datetime', 'released_at' => 'datetime'];
    }

    /** @return BelongsTo<InvoiceReceivable, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(InvoiceReceivable::class, 'invoice_receivable_id');
    }

    /** @return BelongsTo<CustomerPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(CustomerPayment::class, 'customer_payment_id');
    }
}
