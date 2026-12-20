<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property int $id  @property string $ulid  @property int $organization_id  @property int $customer_id  @property string $currency_code */
class ReceivableAccount extends Model
{
    use HasPublicUlid;

    protected $table = 'customer_receivable_accounts';

    protected $guarded = ['id'];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
