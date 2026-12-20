<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $customer_payment_id
 * @property int|null $sales_representative_id
 * @property string $reported_amount
 * @property string $received_amount
 * @property string $difference
 * @property string $status
 * @property string|null $resolution
 */
class CollectionDiscrepancy extends Model
{
    use HasPublicUlid;

    public const OPEN = 'open';

    public const RESOLVED = 'resolved';

    protected $table = 'customer_collection_discrepancies';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    /** @return BelongsTo<CustomerPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(CustomerPayment::class, 'customer_payment_id');
    }
}
