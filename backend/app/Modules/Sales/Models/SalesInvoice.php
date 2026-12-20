<?php

namespace App\Modules\Sales\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesInvoiceStatus;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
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
 * @property int $sales_order_id
 * @property int $customer_id
 * @property string $customer_code
 * @property string $customer_name
 * @property string|null $billing_address
 * @property int|null $sales_representative_id
 * @property int $warehouse_id
 * @property PaymentTerms $payment_terms
 * @property int $credit_period_days
 * @property Carbon $invoice_date
 * @property Carbon|null $due_date
 * @property string $currency_code
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string|null $notes
 * @property SalesInvoiceStatus $status
 * @property string|null $status_reason
 * @property string $financial_posting_status
 * @property int|null $created_by
 * @property int|null $issued_by
 * @property Carbon|null $issued_at
 * @property Carbon $created_at
 */
class SalesInvoice extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => SalesInvoiceStatus::class, 'payment_terms' => PaymentTerms::class, 'invoice_date' => 'date', 'due_date' => 'date', 'issued_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return HasMany<SalesInvoiceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesInvoiceItem::class)->orderBy('line_no');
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
