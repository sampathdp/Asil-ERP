<?php

namespace App\Modules\Imports\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Imports\Enums\AllocationMethod;
use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Imports\Enums\CapitalizationClass;
use App\Modules\Imports\Enums\CostGroup;
use App\Modules\Imports\Enums\CostStatus;
use App\Modules\Imports\Enums\RateType;
use App\Modules\Imports\Models\ImportCostCategory;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Imports\Models\ImportShipmentInvoice;
use App\Modules\Imports\Models\ImportShipmentItem;
use App\Modules\Imports\Services\ShipmentHistory;
use App\Modules\Organization\Models\Organization;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Import charges (freight, customs, insurance, handling, other) and cost
 * categories. A charge stores its own exchange-rate snapshot and, where a
 * Purchasing invoice carries the liability, a link to it. It creates no
 * liability and no payment of its own.
 *
 * A charge held by a draft calculation may still change (the calculation is
 * recalculated before submission); once the calculation is submitted the
 * charge is locked.
 */
final class ManageImportCosts
{
    public function __construct(
        private readonly ManageExchangeRates $rates,
        private readonly ShipmentHistory $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, ImportShipment $shipment, ImportCostCategory $category, ?Supplier $vendor, ?SupplierInvoice $invoice, array $data): ImportShipmentCost
    {
        return DB::transaction(function () use ($actor, $shipment, $category, $vendor, $invoice, $data): ImportShipmentCost {
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if (! $shipment->status->acceptsCosts()) {
                throw new BusinessRuleViolation('Charges cannot be added to a closed or cancelled shipment.', 'SHIPMENT_LOCKED', status: 409);
            }
            if (! $category->is_active) {
                throw ValidationException::withMessages(['category_id' => 'The selected category is inactive.']);
            }

            $cost = new ImportShipmentCost;
            $cost->organization_id = $shipment->organization_id;
            $cost->import_shipment_id = $shipment->id;
            $cost->import_cost_category_id = $category->id;
            $cost->status = CostStatus::Active;
            $cost->created_by = (int) $actor->getAuthIdentifier();
            $this->fill($cost, $shipment, $category, $vendor, $invoice, $data);
            $cost->save();

            $this->history->record($shipment, 'cost_added', null, null, $cost->description, $cost->created_by);
            $this->audit->record('import_cost.created', 'imports', $cost, [], $this->snapshot($cost));

            return $cost;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, ImportShipmentCost $cost, ImportCostCategory $category, ?Supplier $vendor, ?SupplierInvoice $invoice, array $data): ImportShipmentCost
    {
        return DB::transaction(function () use ($actor, $cost, $category, $vendor, $invoice, $data): ImportShipmentCost {
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($cost->import_shipment_id);
            $cost = $this->lockEditable($cost, $shipment);
            $before = $this->snapshot($cost);

            $cost->import_cost_category_id = $category->id;
            $this->fill($cost, $shipment, $category, $vendor, $invoice, $data);
            $cost->save();

            $this->audit->record('import_cost.updated', 'imports', $cost, $before, $this->snapshot($cost), [], (int) $actor->getAuthIdentifier());

            return $cost;
        });
    }

    public function cancel(OrganizationMember $actor, ImportShipmentCost $cost, string $reason): ImportShipmentCost
    {
        return DB::transaction(function () use ($actor, $cost, $reason): ImportShipmentCost {
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($cost->import_shipment_id);
            $cost = $this->lockEditable($cost, $shipment);
            $cost->status = CostStatus::Cancelled;
            $cost->landed_cost_calculation_id = null;
            $cost->notes = trim(($cost->notes ?? '')."\nCancelled: {$reason}");
            $cost->save();
            $this->history->record($shipment, 'cost_cancelled', null, null, $cost->description, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('import_cost.cancelled', 'imports', $cost, ['reason' => $reason]);

            return $cost;
        });
    }

    /**
     * An authorised reviewer confirms (or changes) whether the charge enters
     * inventory cost. Until then the charge blocks submission of a calculation.
     */
    public function reviewClassification(OrganizationMember $actor, ImportShipmentCost $cost, ?CapitalizationClass $class, ?string $note): ImportShipmentCost
    {
        return DB::transaction(function () use ($actor, $cost, $class, $note): ImportShipmentCost {
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($cost->import_shipment_id);
            $cost = $this->lockEditable($cost, $shipment);
            $before = $this->snapshot($cost);
            if ($class !== null && $class !== $cost->capitalization_class && ($note === null || mb_strlen(trim($note)) < 3)) {
                throw ValidationException::withMessages(['note' => 'Explain why the classification was changed.']);
            }
            if ($class !== null) {
                $cost->capitalization_class = $class;
            }
            $cost->classification_note = $note;
            $cost->classification_reviewed_by = (int) $actor->getAuthIdentifier();
            $cost->classification_reviewed_at = now();
            $cost->save();
            $this->audit->record('import_cost.classification_reviewed', 'imports', $cost, $before, $this->snapshot($cost), [], (int) $actor->getAuthIdentifier());

            return $cost;
        });
    }

    // --- categories ------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveCategory(OrganizationMember $actor, ?ImportCostCategory $category, array $data): ImportCostCategory
    {
        return DB::transaction(function () use ($actor, $category, $data): ImportCostCategory {
            $code = strtoupper(trim((string) $data['code']));
            $duplicate = ImportCostCategory::query()->where('organization_id', $actor->organizationId())->where('code', $code)
                ->when($category !== null, fn ($q) => $q->where('id', '!=', $category?->id))->exists();
            if ($duplicate) {
                throw new BusinessRuleViolation("The code {$code} is already used.", 'DUPLICATE_CATEGORY', ['code' => ['The code is already used.']], 409);
            }

            $before = $category === null ? [] : $category->only(['code', 'name', 'cost_group', 'capitalization_class', 'default_allocation_method', 'is_active']);
            $category ??= new ImportCostCategory(['is_system' => false]);
            $category->organization_id = $actor->organizationId();
            $category->code = $code;
            $category->name = (string) $data['name'];
            $category->cost_group = CostGroup::from((string) $data['cost_group']);
            $category->capitalization_class = CapitalizationClass::from((string) $data['capitalization_class']);
            $category->default_allocation_method = AllocationMethod::from((string) $data['default_allocation_method']);
            $category->is_active = (bool) ($data['is_active'] ?? true);
            $category->save();

            $this->audit->record($before === [] ? 'import_cost_category.created' : 'import_cost_category.updated', 'imports', $category, $before, $category->only(['code', 'name', 'cost_group', 'capitalization_class', 'default_allocation_method', 'is_active']), [], (int) $actor->getAuthIdentifier());

            return $category;
        });
    }

    // --- helpers ---------------------------------------------------------------------------------

    private function lockEditable(ImportShipmentCost $cost, ImportShipment $shipment): ImportShipmentCost
    {
        $cost = ImportShipmentCost::query()->lockForUpdate()->findOrFail($cost->id);
        if ($cost->status !== CostStatus::Active) {
            throw new BusinessRuleViolation('A cancelled charge cannot be changed.', 'COST_LOCKED', status: 409);
        }
        if (! $shipment->status->acceptsCosts()) {
            throw new BusinessRuleViolation('Charges of a closed or cancelled shipment cannot be changed.', 'SHIPMENT_LOCKED', status: 409);
        }
        if ($cost->landed_cost_calculation_id !== null) {
            $status = DB::table('import_landed_cost_calculations')->where('id', $cost->landed_cost_calculation_id)->value('status');
            if ($status !== CalculationStatus::Draft->value) {
                throw new BusinessRuleViolation('The charge belongs to a landed-cost calculation that is submitted or posted. Reverse or cancel that calculation first.', 'COST_LOCKED', status: 409);
            }
        }

        return $cost;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fill(ImportShipmentCost $cost, ImportShipment $shipment, ImportCostCategory $category, ?Supplier $vendor, ?SupplierInvoice $invoice, array $data): void
    {
        $base = (string) Organization::query()->whereKey($shipment->organization_id)->value('base_currency');
        $currency = strtoupper((string) $data['currency_code']);
        $amount = BigDecimal::of((string) $data['amount']);
        if (! $amount->isPositive() || $amount->getScale() > 4) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount greater than zero with at most 4 decimals.']);
        }

        if ($currency === $base) {
            $rate = null;
            $rateValue = '1.00000000';
        } else {
            $types = match ($category->cost_group) {
                CostGroup::Customs => [RateType::Customs],
                CostGroup::Freight => [RateType::Freight, RateType::General],
                default => [RateType::General],
            };
            $rate = $this->rates->requireApproved($shipment->organization_id, isset($data['exchange_rate_id']) ? (string) $data['exchange_rate_id'] : null, $currency, $types, 'exchange_rate_id');
            $rateValue = $rate->rate;
        }
        $baseAmount = $amount->multipliedBy($rateValue)->toScale(4, RoundingMode::HalfUp);
        if (! $baseAmount->isPositive()) {
            throw ValidationException::withMessages(['amount' => 'The converted amount rounds to zero.']);
        }

        if ($invoice !== null && ! ImportShipmentInvoice::query()->where('import_shipment_id', $shipment->id)->where('supplier_invoice_id', $invoice->id)->exists()) {
            throw ValidationException::withMessages(['supplier_invoice_id' => 'Link the invoice to the shipment first.']);
        }

        $method = ($data['allocation_method'] ?? null) !== null ? AllocationMethod::from((string) $data['allocation_method']) : $category->default_allocation_method;
        $manual = null;
        if ($method === AllocationMethod::Manual) {
            $manual = $this->manualAllocations($shipment, (array) ($data['manual_allocations'] ?? []), $baseAmount);
        }

        $class = ($data['capitalization_class'] ?? null) !== null ? CapitalizationClass::from((string) $data['capitalization_class']) : $category->capitalization_class;
        $classChanged = $cost->exists === false || $cost->capitalization_class !== $class || $cost->import_cost_category_id !== $category->id;
        if ($classChanged) {
            // Any change to what the charge is, or how it is classified, needs a fresh review.
            $cost->classification_reviewed_by = null;
            $cost->classification_reviewed_at = null;
        }

        $cost->description = (string) $data['description'];
        $cost->vendor_name = $data['vendor_name'] ?? null;
        $cost->vendor_supplier_id = $vendor?->id;
        $cost->supplier_invoice_id = $invoice?->id;
        $cost->invoice_reference = $data['invoice_reference'] ?? null;
        $cost->reference_document = $data['reference_document'] ?? null;
        $cost->cost_date = $data['cost_date'];
        $cost->amount = (string) $amount->toScale(4);
        $cost->currency_code = $currency;
        $cost->exchange_rate_id = $rate?->id;
        $cost->exchange_rate = $rateValue;
        $cost->base_amount = (string) $baseAmount;
        $cost->capitalization_class = $class;
        $cost->allocation_method = $method;
        $cost->manual_allocations = $manual;
        $cost->is_estimate = (bool) ($data['is_estimate'] ?? false);
        $cost->assessment_reference = $data['assessment_reference'] ?? null;
        $cost->notes = $data['notes'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $input  item public id => amount
     * @return array<string, string> item public id => amount (base currency)
     */
    private function manualAllocations(ImportShipment $shipment, array $input, BigDecimal $total): array
    {
        $ulids = ImportShipmentItem::query()->where('import_shipment_id', $shipment->id)->pluck('ulid')->all();
        $sum = BigDecimal::zero();
        $result = [];
        foreach ($input as $ulid => $value) {
            if (! in_array($ulid, $ulids, true)) {
                throw ValidationException::withMessages(['manual_allocations' => 'A manual allocation names an item that is not on the shipment.']);
            }
            $part = BigDecimal::of((string) $value)->toScale(4, RoundingMode::HalfUp);
            if ($part->isNegative()) {
                throw ValidationException::withMessages(['manual_allocations' => 'Manual allocations cannot be negative.']);
            }
            $sum = $sum->plus($part);
            $result[$ulid] = (string) $part;
        }
        if (! $sum->isEqualTo($total)) {
            throw new BusinessRuleViolation("The manual allocation adds up to {$sum} but the charge is {$total} in the base currency.", 'MANUAL_ALLOCATION_MISMATCH', ['manual_allocations' => ['Manual allocations must add up exactly to the converted amount.']]);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ImportShipmentCost $cost): array
    {
        return [
            'category' => $cost->import_cost_category_id, 'description' => $cost->description, 'amount' => $cost->amount, 'currency_code' => $cost->currency_code,
            'exchange_rate' => $cost->exchange_rate, 'base_amount' => $cost->base_amount, 'capitalization_class' => $cost->capitalization_class->value,
            'allocation_method' => $cost->allocation_method->value, 'is_estimate' => $cost->is_estimate, 'status' => $cost->status->value,
            'reviewed' => $cost->classification_reviewed_at !== null,
        ];
    }
}
