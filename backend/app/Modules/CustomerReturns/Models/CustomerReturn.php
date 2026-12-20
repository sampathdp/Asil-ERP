<?php

namespace App\Modules\CustomerReturns\Models;

use App\Modules\CustomerReturns\Enums\CustomerReturnStatus;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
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
 * @property int $customer_id
 * @property string $customer_code
 * @property string $customer_name
 * @property int $sales_invoice_id
 * @property int $sales_order_id
 * @property int $warehouse_id
 * @property int|null $sales_representative_id
 * @property Carbon $return_date
 * @property string $currency_code
 * @property string|null $notes
 * @property CustomerReturnStatus $status
 * @property string|null $status_reason
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property int|null $received_by
 * @property int|null $inspected_by
 * @property int|null $completed_by
 * @property Carbon|null $submitted_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $received_at
 * @property Carbon|null $inspected_at
 * @property Carbon|null $completed_at
 * @property int|null $stock_posting_id
 * @property int|null $stock_adjustment_id
 * @property Carbon $created_at
 */
class CustomerReturn extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => CustomerReturnStatus::class,
            'return_date' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'received_at' => 'datetime',
            'inspected_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    /** @return BelongsTo<SalesOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<StockAdjustment, $this> */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(StockAdjustment::class, 'stock_adjustment_id');
    }

    /** @return HasMany<CustomerReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CustomerReturnItem::class)->orderBy('line_no');
    }

    /** @return HasMany<CustomerCreditNote, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CustomerCreditNote::class);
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
    public function inspector(): BelongsTo
    {
        return $this->userRelation('inspected_by');
    }
}
