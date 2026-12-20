<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\AccountsReceivable\Enums\AdjustmentStatus;
use App\Modules\AccountsReceivable\Enums\AdjustmentType;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property string $number
 * @property int $customer_id
 * @property AdjustmentType $adjustment_type
 * @property string $currency_code
 * @property string $amount
 * @property Carbon $adjustment_date
 * @property string $reason
 * @property int|null $document_file_id
 * @property AdjustmentStatus $status
 * @property string|null $status_reason
 * @property int|null $ledger_entry_id
 * @property int|null $created_by
 * @property int|null $approved_by
 */
class CustomerAdjustment extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['adjustment_type' => AdjustmentType::class, 'status' => AdjustmentStatus::class, 'adjustment_date' => 'date', 'approved_at' => 'datetime'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
