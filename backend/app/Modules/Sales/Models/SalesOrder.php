<?php

namespace App\Modules\Sales\Models;

use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Enums\SalesOrderStatus;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Collection;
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
 * @property string|null $delivery_address
 * @property int|null $sales_representative_id
 * @property SalesChannel $sales_channel
 * @property PaymentTerms $payment_terms
 * @property int $warehouse_id
 * @property Carbon $order_date
 * @property Carbon|null $required_date
 * @property string|null $customer_reference
 * @property string $currency_code
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string|null $notes
 * @property SalesOrderStatus $status
 * @property string|null $status_reason
 * @property int $revision_no
 * @property string $credit_check
 * @property string|null $credit_override_reason
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon $created_at
 * @property-read Collection<int, SalesOrderItem> $items
 */
class SalesOrder extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => SalesOrderStatus::class,
            'sales_channel' => SalesChannel::class,
            'payment_terms' => PaymentTerms::class,
            'order_date' => 'date',
            'required_date' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return HasMany<SalesOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<SalesRepresentative, $this> */
    public function representative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'sales_representative_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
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
}
