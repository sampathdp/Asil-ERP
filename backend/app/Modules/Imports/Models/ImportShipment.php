<?php

namespace App\Modules\Imports\Models;

use App\Modules\Imports\Enums\ShipmentStatus;
use App\Modules\Imports\Enums\ShipmentType;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Models\Supplier;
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
 * @property string $name
 * @property int $supplier_id
 * @property ShipmentStatus $status
 * @property string|null $status_reason
 * @property ShipmentType $shipment_type
 * @property string|null $shipping_method
 * @property string|null $origin_country
 * @property string|null $origin_port
 * @property string|null $destination_country
 * @property string|null $destination_port
 * @property int $destination_warehouse_id
 * @property Carbon|null $booking_date
 * @property Carbon|null $dispatch_date
 * @property Carbon|null $estimated_arrival_date
 * @property Carbon|null $actual_arrival_date
 * @property Carbon|null $customs_clearance_date
 * @property string|null $freight_forwarder
 * @property string|null $shipping_agent
 * @property string|null $tracking_reference
 * @property string|null $bill_of_lading_number
 * @property string|null $airway_bill_number
 * @property string|null $container_number
 * @property string|null $notes
 * @property string|null $internal_remarks
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Supplier $supplier
 * @property-read Warehouse $warehouse
 * @property-read Collection<int, ImportShipmentItem> $items
 * @property-read Collection<int, ImportShipmentOrder> $orderLinks
 * @property-read Collection<int, ImportShipmentInvoice> $invoiceLinks
 * @property-read Collection<int, ImportShipmentGrnLink> $receiptLinks
 */
class ImportShipment extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'shipment_type' => ShipmentType::class,
            'booking_date' => 'date',
            'dispatch_date' => 'date',
            'estimated_arrival_date' => 'date',
            'actual_arrival_date' => 'date',
            'customs_clearance_date' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    /** @return HasMany<ImportShipmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ImportShipmentItem::class)->orderBy('line_no');
    }

    /** @return HasMany<ImportShipmentOrder, $this> */
    public function orderLinks(): HasMany
    {
        return $this->hasMany(ImportShipmentOrder::class)->orderBy('id');
    }

    /** @return HasMany<ImportShipmentInvoice, $this> */
    public function invoiceLinks(): HasMany
    {
        return $this->hasMany(ImportShipmentInvoice::class)->orderBy('id');
    }

    /** @return HasMany<ImportShipmentGrnLink, $this> */
    public function receiptLinks(): HasMany
    {
        return $this->hasMany(ImportShipmentGrnLink::class)->orderBy('id');
    }

    /** @return HasMany<ImportShipmentCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(ImportShipmentCost::class)->orderBy('cost_date')->orderBy('id');
    }

    /** @return HasMany<ImportAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(ImportAttachment::class)->orderBy('id');
    }

    /** @return HasMany<ImportLandedCostCalculation, $this> */
    public function calculations(): HasMany
    {
        return $this->hasMany(ImportLandedCostCalculation::class)->orderByDesc('id');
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

    /**
     * Purchase orders are reached through the link rows.
     *
     * @return list<PurchaseOrder>
     */
    public function orders(): array
    {
        return $this->orderLinks->map(fn (ImportShipmentOrder $l) => $l->order)->all();
    }
}
