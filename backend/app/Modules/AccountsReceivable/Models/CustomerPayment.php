<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\AccountsReceivable\Enums\PaymentMethod;
use App\Modules\AccountsReceivable\Enums\PaymentStatus;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property string $number
 * @property int $customer_id
 * @property PaymentMethod $method
 * @property string $currency_code
 * @property string $amount
 * @property string $reported_amount
 * @property string $allocated_amount
 * @property Carbon $collection_date
 * @property int|null $collected_by_representative_id
 * @property string|null $reference
 * @property string|null $bank_name
 * @property string|null $account_last4
 * @property Carbon|null $transfer_date
 * @property int|null $slip_file_id
 * @property string|null $notes
 * @property PaymentStatus $status
 * @property string|null $status_reason
 * @property int|null $ledger_entry_id
 * @property int|null $reversal_entry_id
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $rejected_at
 * @property Carbon|null $reversed_at
 * @property Carbon|null $created_at
 */
class CustomerPayment extends Model
{
    use HasPublicUlid;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class, 'status' => PaymentStatus::class,
            'collection_date' => 'date', 'transfer_date' => 'date',
            'submitted_at' => 'datetime', 'verified_at' => 'datetime', 'rejected_at' => 'datetime', 'reversed_at' => 'datetime',
        ];
    }

    /** Amount not yet promised or applied to invoices (an advance when the payment is verified). */
    public function unallocated(): string
    {
        return (string) BigDecimal::of($this->amount)->minus($this->allocated_amount)->toScale(4);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasOne<CustomerCheque, $this> */
    public function cheque(): HasOne
    {
        return $this->hasOne(CustomerCheque::class);
    }

    /** @return HasMany<CustomerAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerAllocation::class);
    }
}
