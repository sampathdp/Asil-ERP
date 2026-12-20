<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\AccountsReceivable\Enums\ChequeStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $customer_payment_id
 * @property int $customer_id
 * @property string $cheque_number
 * @property string $bank_name
 * @property string|null $bank_branch
 * @property Carbon $cheque_date
 * @property Carbon $received_date
 * @property string $amount
 * @property ChequeStatus $status
 * @property string|null $status_reason
 * @property string|null $deposit_account
 * @property string|null $deposit_reference
 * @property Carbon|null $deposited_on
 * @property Carbon|null $cleared_on
 * @property Carbon|null $dishonoured_on
 */
class CustomerCheque extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ChequeStatus::class, 'cheque_date' => 'date', 'received_date' => 'date',
            'deposited_on' => 'date', 'cleared_on' => 'date', 'dishonoured_on' => 'date',
        ];
    }

    /** @return BelongsTo<CustomerPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(CustomerPayment::class, 'customer_payment_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
