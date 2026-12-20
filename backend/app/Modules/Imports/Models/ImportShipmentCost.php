<?php

namespace App\Modules\Imports\Models;

use App\Modules\Imports\Enums\AllocationMethod;
use App\Modules\Imports\Enums\CapitalizationClass;
use App\Modules\Imports\Enums\CostStatus;
use App\Modules\Inventory\Models\Concerns\ReferencesUsers;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Shared\Models\Concerns\HasPublicUlid;
use App\Modules\Suppliers\Models\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One import charge with its own exchange-rate snapshot. It never carries a
 * liability: where an invoice exists it is the Purchasing invoice (linked),
 * and payment stays in Purchasing.
 *
 * @property int $id
 * @property string $ulid
 * @property int $organization_id
 * @property int $import_shipment_id
 * @property int $import_cost_category_id
 * @property string $description
 * @property string|null $vendor_name
 * @property int|null $vendor_supplier_id
 * @property int|null $supplier_invoice_id
 * @property string|null $invoice_reference
 * @property string|null $reference_document
 * @property Carbon $cost_date
 * @property string $amount
 * @property string $currency_code
 * @property int|null $exchange_rate_id
 * @property string $exchange_rate
 * @property string $base_amount
 * @property CapitalizationClass $capitalization_class
 * @property int|null $classification_reviewed_by
 * @property Carbon|null $classification_reviewed_at
 * @property string|null $classification_note
 * @property AllocationMethod $allocation_method
 * @property array<string, string>|null $manual_allocations
 * @property bool $is_estimate
 * @property string|null $assessment_reference
 * @property CostStatus $status
 * @property int|null $landed_cost_calculation_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property-read ImportCostCategory $category
 * @property-read ImportShipment $shipment
 */
class ImportShipmentCost extends Model
{
    use HasPublicUlid;
    use ReferencesUsers;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'cost_date' => 'date',
            'capitalization_class' => CapitalizationClass::class,
            'allocation_method' => AllocationMethod::class,
            'status' => CostStatus::class,
            'is_estimate' => 'boolean',
            'manual_allocations' => 'array',
            'classification_reviewed_at' => 'datetime',
        ];
    }

    public function isReviewed(): bool
    {
        return $this->classification_reviewed_at !== null;
    }

    /** @return BelongsTo<ImportCostCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ImportCostCategory::class, 'import_cost_category_id');
    }

    /** @return BelongsTo<ImportShipment, $this> */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(ImportShipment::class, 'import_shipment_id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function vendorSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'vendor_supplier_id');
    }

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    /** @return BelongsTo<ImportExchangeRate, $this> */
    public function rate(): BelongsTo
    {
        return $this->belongsTo(ImportExchangeRate::class, 'exchange_rate_id');
    }

    /** @return BelongsTo<ImportLandedCostCalculation, $this> */
    public function calculation(): BelongsTo
    {
        return $this->belongsTo(ImportLandedCostCalculation::class, 'landed_cost_calculation_id');
    }

    /** @return BelongsTo<Model, $this> */
    public function creator(): BelongsTo
    {
        return $this->userRelation('created_by');
    }
}
