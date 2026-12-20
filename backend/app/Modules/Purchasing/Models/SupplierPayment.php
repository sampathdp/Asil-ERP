<?php

namespace App\Modules\Purchasing\Models;

use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Purchasing\Enums\ChequeStatus;
use App\Modules\Purchasing\Enums\PaymentMethod;
use App\Modules\Purchasing\Enums\SupplierPaymentStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property string $number
 * @property int $supplier_id
 * @property Carbon $payment_date
 * @property string $currency_code
 * @property string $amount
 * @property string $allocated_amount
 * @property PaymentMethod $method
 * @property string|null $bank_account_reference
 * @property string|null $transaction_reference
 * @property string|null $cheque_number
 * @property Carbon|null $cheque_date
 * @property ChequeStatus|null $cheque_status
 * @property string|null $cheque_status_reason
 * @property string|null $notes
 * @property SupplierPaymentStatus $status
 * @property string|null $status_reason
 * @property int|null $ledger_entry_id
 * @property int|null $reversal_ledger_entry_id
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon $created_at
 * @property-read Supplier $supplier
 */
class SupplierPayment extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => SupplierPaymentStatus::class,
            'method' => PaymentMethod::class,
            'cheque_status' => ChequeStatus::class,
            'payment_date' => 'date',
            'cheque_date' => 'date',
            'bank_account_reference' => 'encrypted',
            'cheque_number' => 'encrypted',
            'approved_at' => 'datetime',
            'posted_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    /** Part of the payment not yet allocated to an invoice (an advance / supplier credit). */
    public function unallocated(): BigDecimal
    {
        return BigDecimal::of($this->amount)->minus($this->allocated_amount);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<SupplierPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(SupplierPaymentAllocation::class)->orderBy('id');
    }

    /** @return BelongsTo<SupplierLedgerEntry, $this> */
    public function ledgerEntry(): BelongsTo
    {
        return $this->belongsTo(SupplierLedgerEntry::class, 'ledger_entry_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function approver(): BelongsTo
    {
        return $this->userRelation('approved_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function poster(): BelongsTo
    {
        return $this->userRelation('posted_by');
    }
}
