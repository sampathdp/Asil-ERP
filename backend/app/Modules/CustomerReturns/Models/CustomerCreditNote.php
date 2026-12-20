<?php

namespace App\Modules\CustomerReturns\Models;

use App\Modules\CustomerReturns\Enums\CreditNoteStatus;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int|null $branch_id
 * @property string $number
 * @property int $customer_return_id
 * @property int $sales_invoice_id
 * @property int $customer_id
 * @property int|null $sales_representative_id
 * @property string $customer_code
 * @property string $customer_name
 * @property Carbon $credit_date
 * @property string $currency_code
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string|null $notes
 * @property CreditNoteStatus $status
 * @property string|null $status_reason
 * @property string $financial_posting_status
 * @property int|null $created_by
 * @property int|null $issued_by
 * @property Carbon|null $issued_at
 * @property Carbon $created_at
 */
class CustomerCreditNote extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => CreditNoteStatus::class, 'credit_date' => 'date', 'issued_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    /** @return BelongsTo<CustomerReturn, $this> */
    public function customerReturn(): BelongsTo
    {
        return $this->belongsTo(CustomerReturn::class);
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return HasMany<CustomerCreditNoteItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerCreditNoteItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }

    /** @return BelongsTo<Model, $this> */
    public function issuer(): BelongsTo
    {
        return $this->userRelation('issued_by');
    }
}
