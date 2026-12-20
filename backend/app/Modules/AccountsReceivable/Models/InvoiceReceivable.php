<?php

namespace App\Modules\AccountsReceivable\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property int $customer_id
 * @property int $sales_invoice_id
 * @property int $entry_id
 * @property int|null $sales_representative_id
 * @property string $number
 * @property string $currency_code
 * @property Carbon $invoice_date
 * @property Carbon $due_date
 * @property string $total
 * @property string $settled_amount
 * @property string $reserved_amount
 * @property bool $is_disputed
 * @property string|null $dispute_reason
 */
class InvoiceReceivable extends Model
{
    use HasPublicUlid;

    protected $table = 'customer_invoice_receivables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['invoice_date' => 'date', 'due_date' => 'date', 'is_disputed' => 'boolean'];
    }

    /** What the customer still owes on this invoice (applied settlements only). */
    public function outstanding(): string
    {
        return (string) BigDecimal::of($this->total)->minus($this->settled_amount)->toScale(4);
    }

    /** What can still be allocated: total less settled and reserved. */
    public function allocatable(): string
    {
        return (string) BigDecimal::of($this->total)->minus($this->settled_amount)->minus($this->reserved_amount)->toScale(4);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<ReceivableEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(ReceivableEntry::class, 'entry_id');
    }

    /** @return HasMany<CustomerAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerAllocation::class, 'invoice_receivable_id');
    }
}
