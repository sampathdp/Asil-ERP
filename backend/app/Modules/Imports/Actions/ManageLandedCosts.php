<?php

namespace App\Modules\Imports\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Imports\Enums\CostGroup;
use App\Modules\Imports\Enums\CostStatus;
use App\Modules\Imports\Enums\ShipmentStatus;
use App\Modules\Imports\Models\ImportAttachment;
use App\Modules\Imports\Models\ImportCostAllocation;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Imports\Models\ImportLandedCostLine;
use App\Modules\Imports\Models\ImportLandedCostPosting;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Imports\Models\ImportShipmentItem;
use App\Modules\Imports\Services\LandedCostCalculator;
use App\Modules\Imports\Services\ShipmentHistory;
use App\Modules\Imports\Services\ShipmentReceiving;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Landed-cost calculations: build, review, approve, post, reverse.
 *
 * A calculation holds the shipment's active charges (one open calculation per
 * shipment; a charge belongs to at most one active calculation). Figures are
 * reproducible from the stored snapshot. Posting adds the capitalised part of
 * the allocation to the product cost pool through StockLedger::post() as a
 * value-only movement (ADR-048) and never touches stock quantities.
 *
 * Which part reaches the pool (ADR-051, approved treatment): per product, the
 * allocation attributable to received goods that are still on hand. Goods
 * already sold or consumed have left the pool at the old average, so their
 * share is recorded as "unabsorbed" and reported for accounting; nothing is
 * posted to it and no accounting entry is invented.
 *
 * Lock order: calculation -> products (ascending id) -> cost pools (inside the ledger).
 */
final class ManageLandedCosts
{
    public function __construct(
        private readonly LandedCostCalculator $calculator,
        private readonly ShipmentReceiving $receiving,
        private readonly StockLedger $ledger,
        private readonly PurchasingNumbers $numbers,
        private readonly ShipmentHistory $history,
        private readonly AuditLogger $audit,
    ) {}

    public function create(OrganizationMember $actor, ImportShipment $shipment): ImportLandedCostCalculation
    {
        $this->numbers->ensureSeries($shipment->organization_id, DocumentType::LandedCostCalculation);

        return DB::transaction(function () use ($actor, $shipment): ImportLandedCostCalculation {
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if (in_array($shipment->status, [ShipmentStatus::Draft, ShipmentStatus::PendingApproval, ShipmentStatus::Cancelled, ShipmentStatus::Closed], true)) {
                throw new BusinessRuleViolation('Landed cost can be prepared for an approved, open shipment.', 'SHIPMENT_NOT_READY', status: 409);
            }
            $open = ImportLandedCostCalculation::query()->where('import_shipment_id', $shipment->id)
                ->whereIn('status', [CalculationStatus::Draft->value, CalculationStatus::PendingReview->value, CalculationStatus::Approved->value])->exists();
            if ($open) {
                throw new BusinessRuleViolation('This shipment already has a landed-cost calculation in progress. Post or cancel it first.', 'CALCULATION_OPEN', status: 409);
            }

            $calculation = new ImportLandedCostCalculation;
            $calculation->organization_id = $shipment->organization_id;
            $calculation->import_shipment_id = $shipment->id;
            $calculation->number = $this->numbers->next($shipment->organization_id, DocumentType::LandedCostCalculation);
            $calculation->status = CalculationStatus::Draft;
            $calculation->currency_code = (string) Organization::query()->whereKey($shipment->organization_id)->value('base_currency');
            $calculation->created_by = (int) $actor->getAuthIdentifier();
            $calculation->snapshot = [];
            $calculation->save();

            $this->rebuild($calculation, $shipment);
            $this->history->record($shipment, 'landed_cost_created', null, null, $calculation->number, $calculation->created_by);
            $this->audit->record('landed_cost.created', 'imports', $calculation, [], $this->totalsSnapshot($calculation));

            return $calculation;
        }, attempts: 3);
    }

    /** Re-reads items and charges into a draft (charges added or edited since). */
    public function recalculate(OrganizationMember $actor, ImportLandedCostCalculation $calculation): ImportLandedCostCalculation
    {
        return DB::transaction(function () use ($actor, $calculation): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            if (! $calculation->status->isEditable()) {
                throw new BusinessRuleViolation('Only a draft calculation can be recalculated.', 'CALCULATION_LOCKED', status: 409);
            }
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($calculation->import_shipment_id);
            $before = $this->totalsSnapshot($calculation);
            $this->rebuild($calculation, $shipment);
            $this->audit->record('landed_cost.recalculated', 'imports', $calculation, $before, $this->totalsSnapshot($calculation), [], (int) $actor->getAuthIdentifier());

            return $calculation;
        });
    }

    public function submit(OrganizationMember $actor, ImportLandedCostCalculation $calculation): ImportLandedCostCalculation
    {
        return DB::transaction(function () use ($actor, $calculation): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            $calculation->status->assertCanTransitionTo(CalculationStatus::PendingReview);
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($calculation->import_shipment_id);

            // Always submit what the charges say today.
            $this->rebuild($calculation, $shipment);
            $blockers = $this->blockers($calculation);
            if ($blockers !== []) {
                throw new BusinessRuleViolation('The calculation cannot be submitted: '.implode('; ', array_column($blockers, 'message')).'.', 'CALCULATION_NOT_READY', ['calculation' => array_column($blockers, 'message')]);
            }

            $calculation->status = CalculationStatus::PendingReview;
            $calculation->submitted_by = (int) $actor->getAuthIdentifier();
            $calculation->submitted_at = now();
            $calculation->save();
            $this->audit->recordUpdate('landed_cost.submitted', 'imports', $calculation);

            return $calculation;
        });
    }

    public function reject(OrganizationMember $actor, ImportLandedCostCalculation $calculation, string $reason): ImportLandedCostCalculation
    {
        return DB::transaction(function () use ($actor, $calculation, $reason): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            $calculation->status->assertCanTransitionTo(CalculationStatus::Draft);
            $calculation->status = CalculationStatus::Draft;
            $calculation->status_reason = $reason;
            $calculation->submitted_by = null;
            $calculation->submitted_at = null;
            $calculation->save();
            $this->audit->recordUpdate('landed_cost.rejected', 'imports', $calculation, ['reason' => $reason, 'by' => (int) $actor->getAuthIdentifier()]);

            return $calculation;
        });
    }

    public function approve(OrganizationMember $actor, ImportLandedCostCalculation $calculation): ImportLandedCostCalculation
    {
        return DB::transaction(function () use ($actor, $calculation): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            $calculation->status->assertCanTransitionTo(CalculationStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($calculation->created_by === $actorId || $calculation->submitted_by === $actorId) {
                throw new BusinessRuleViolation('A landed-cost calculation must be approved by someone other than the person who prepared or submitted it.', 'SELF_APPROVAL', [], 403);
            }
            $blockers = $this->blockers($calculation);
            if ($blockers !== []) {
                throw new BusinessRuleViolation('The calculation is no longer ready: '.implode('; ', array_column($blockers, 'message')).'.', 'CALCULATION_NOT_READY');
            }

            $calculation->status = CalculationStatus::Approved;
            $calculation->approved_by = $actorId;
            $calculation->approved_at = now();
            $calculation->save();
            $this->audit->recordUpdate('landed_cost.approved', 'imports', $calculation);

            return $calculation;
        });
    }

    public function cancel(OrganizationMember $actor, ImportLandedCostCalculation $calculation, string $reason): ImportLandedCostCalculation
    {
        return DB::transaction(function () use ($actor, $calculation, $reason): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            $calculation->status->assertCanTransitionTo(CalculationStatus::Cancelled);
            ImportShipmentCost::query()->where('landed_cost_calculation_id', $calculation->id)->update(['landed_cost_calculation_id' => null]);
            $calculation->status = CalculationStatus::Cancelled;
            $calculation->status_reason = $reason;
            $calculation->save();
            $this->audit->recordUpdate('landed_cost.cancelled', 'imports', $calculation, ['reason' => $reason, 'by' => (int) $actor->getAuthIdentifier()]);

            return $calculation;
        });
    }

    /**
     * Posts the approved calculation to inventory valuation. Exactly once:
     * the status check under the row lock and the unique key on
     * import_landed_cost_postings (and on stock_postings' source) both refuse a second post.
     */
    public function post(OrganizationMember $actor, ImportLandedCostCalculation $calculation): ImportLandedCostCalculation
    {
        $this->numbers->ensureSeries($calculation->organization_id, DocumentType::LandedCostAdjustment);

        return DB::transaction(function () use ($actor, $calculation): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            if ($calculation->status === CalculationStatus::Posted || $calculation->status === CalculationStatus::Reversed) {
                throw new BusinessRuleViolation('This landed cost has already been posted.', 'LANDED_COST_ALREADY_POSTED', status: 409);
            }
            $calculation->status->assertCanTransitionTo(CalculationStatus::Posted);
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($calculation->import_shipment_id);
            if (! in_array($shipment->status, [ShipmentStatus::PartiallyReceived, ShipmentStatus::FullyReceived], true)) {
                throw new BusinessRuleViolation('Landed cost is posted once goods have been received: mark the shipment partially or fully received first.', 'SHIPMENT_NOT_RECEIVED', status: 409);
            }

            $shipment->load('items');
            $received = $this->receiving->quantities($shipment);
            $lines = ImportLandedCostLine::query()->where('import_landed_cost_calculation_id', $calculation->id)->orderBy('id')->get();
            $items = ImportShipmentItem::query()->whereIn('id', $lines->pluck('import_shipment_item_id'))->get()->keyBy('id');

            // Lock the products first (ledger lock order), then read the pools.
            $productIds = $lines->pluck('product_id')->unique()->sort()->values()->all();
            Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
            $pools = ProductCostPool::query()->whereIn('product_id', $productIds)->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');

            $receivedByProduct = [];
            foreach ($lines as $line) {
                $item = $items->get($line->import_shipment_item_id);
                $row = $received[$item->id] ?? null;
                $line->received_quantity = (string) ($row === null ? BigDecimal::zero() : BigDecimal::min(BigDecimal::of($row['received']), BigDecimal::of($item->quantity_shipped)))->toScale(4);
                $receivedByProduct[$line->product_id] = ($receivedByProduct[$line->product_id] ?? BigDecimal::zero())->plus($line->received_quantity);
            }

            $perProduct = [];
            $totalPosted = BigDecimal::zero();
            $totalUnabsorbed = BigDecimal::zero();
            foreach ($lines as $line) {
                $item = $items->get($line->import_shipment_item_id);
                $poolQuantity = BigDecimal::of($pools->has($line->product_id) ? $pools->get($line->product_id)->quantity : '0');
                $productReceived = $receivedByProduct[$line->product_id];
                $absorbedQuantity = BigDecimal::min($poolQuantity, $productReceived);
                $allocated = BigDecimal::of($line->allocated_total);

                $absorbed = BigDecimal::zero()->toScale(4);
                if ($allocated->isPositive() && $absorbedQuantity->isPositive()) {
                    $absorbed = $allocated->multipliedBy($line->received_quantity)->multipliedBy($absorbedQuantity)
                        ->dividedBy(BigDecimal::of($item->quantity_shipped)->multipliedBy($productReceived), 4, RoundingMode::HalfUp);
                }
                $line->pool_quantity_at_posting = (string) $poolQuantity->toScale(4);
                $line->posted_value = (string) $absorbed;
                $line->unabsorbed_value = (string) $allocated->minus($absorbed)->toScale(4);
                $line->save();

                $perProduct[$line->product_id] = ($perProduct[$line->product_id] ?? BigDecimal::zero())->plus($absorbed);
                $totalPosted = $totalPosted->plus($absorbed);
                $totalUnabsorbed = $totalUnabsorbed->plus($line->unabsorbed_value);
            }

            $adjustmentNumber = $this->numbers->next($calculation->organization_id, DocumentType::LandedCostAdjustment);
            $stockPosting = null;
            $movements = [];
            foreach ($perProduct as $productId => $value) {
                if ($value->isPositive()) {
                    $movements[] = new MovementInstruction(
                        type: MovementType::LandedCostIn,
                        productId: (int) $productId,
                        warehouseId: $shipment->destination_warehouse_id,
                        locationId: null,
                        quantity: BigDecimal::zero(),
                        totalValue: $value,
                        field: 'lines.'.count($movements),
                    );
                }
            }
            if ($movements !== []) {
                $stockPosting = $this->ledger->post(new PostingInstruction(
                    organizationId: $calculation->organization_id,
                    warehouseId: $shipment->destination_warehouse_id,
                    type: PostingType::LandedCostAdjustment,
                    source: $calculation,
                    referenceNumber: $adjustmentNumber,
                    transactionDate: BusinessDates::today($calculation->organization_id),
                    postedBy: (int) $actor->getAuthIdentifier(),
                    movements: $movements,
                    notes: mb_substr("Landed cost {$calculation->number} for shipment {$shipment->number}", 0, 500),
                ));
            }

            $posting = new ImportLandedCostPosting([
                'import_landed_cost_calculation_id' => $calculation->id,
                'kind' => 'post',
                'number' => $adjustmentNumber,
                'stock_posting_id' => $stockPosting?->id,
                'total_value' => (string) $totalPosted->toScale(4),
                'unabsorbed_value' => (string) $totalUnabsorbed->toScale(4),
            ]);
            $posting->organization_id = $calculation->organization_id;
            $posting->posted_by = (int) $actor->getAuthIdentifier();
            $posting->save();

            $calculation->status = CalculationStatus::Posted;
            $calculation->posted_by = (int) $actor->getAuthIdentifier();
            $calculation->posted_at = now();
            $calculation->posted_total = (string) $totalPosted->toScale(4);
            $calculation->unabsorbed_total = (string) $totalUnabsorbed->toScale(4);
            $calculation->save();

            $this->history->record($shipment, 'landed_cost_posted', null, null, $adjustmentNumber, (int) $actor->getAuthIdentifier());
            $this->audit->record('landed_cost.posted', 'imports', $calculation, [], [
                'adjustment' => $adjustmentNumber, 'posted_total' => $calculation->posted_total, 'unabsorbed_total' => $calculation->unabsorbed_total,
            ]);

            return $calculation;
        }, attempts: 3);
    }

    /**
     * Reverses a posted landed cost with an opposite value-only posting. Only
     * the part still carried by stock on hand can leave the pool (the rest
     * went out with sold goods and is recorded as unrecovered); the
     * calculation's charges are released so a corrected one can be prepared.
     */
    public function reverse(OrganizationMember $actor, ImportLandedCostCalculation $calculation, string $reason): ImportLandedCostCalculation
    {
        $this->numbers->ensureSeries($calculation->organization_id, DocumentType::LandedCostAdjustment);

        return DB::transaction(function () use ($actor, $calculation, $reason): ImportLandedCostCalculation {
            $calculation = $this->lock($calculation);
            $calculation->status->assertCanTransitionTo(CalculationStatus::Reversed);
            $shipment = ImportShipment::query()->lockForUpdate()->findOrFail($calculation->import_shipment_id);
            $original = ImportLandedCostPosting::query()->where('import_landed_cost_calculation_id', $calculation->id)->where('kind', 'post')->firstOrFail();

            $lines = ImportLandedCostLine::query()->where('import_landed_cost_calculation_id', $calculation->id)->orderBy('id')->get();
            $productIds = $lines->pluck('product_id')->unique()->sort()->values()->all();
            Product::query()->whereIn('id', $productIds)->orderBy('id')->lockForUpdate()->get();
            $pools = ProductCostPool::query()->whereIn('product_id', $productIds)->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');

            $reversalNumber = $this->numbers->next($calculation->organization_id, DocumentType::LandedCostAdjustment);
            $movements = [];
            $total = BigDecimal::zero();
            $unrecovered = BigDecimal::zero();
            $originalPosting = $original->stock_posting_id === null ? null : StockPosting::query()->findOrFail($original->stock_posting_id);

            if ($originalPosting !== null) {
                foreach ($originalPosting->movements()->orderBy('id')->get() as $movement) {
                    $productLines = $lines->where('product_id', $movement->product_id);
                    $received = $productLines->reduce(fn (BigDecimal $c, ImportLandedCostLine $l) => $c->plus($l->received_quantity ?? '0'), BigDecimal::zero());
                    $poolAtPosting = BigDecimal::of($productLines->first()->pool_quantity_at_posting ?? '0');
                    $basis = BigDecimal::min($poolAtPosting, $received);
                    $pool = $pools->get($movement->product_id);
                    $poolQuantity = BigDecimal::of($pool->quantity ?? '0');
                    $poolValue = BigDecimal::of($pool->total_value ?? '0');
                    $originalValue = BigDecimal::of($movement->total_value);

                    $value = BigDecimal::zero();
                    if ($basis->isPositive() && $poolQuantity->isPositive()) {
                        $value = $originalValue->multipliedBy(BigDecimal::min($poolQuantity, $basis))->dividedBy($basis, 4, RoundingMode::HalfUp);
                        $value = BigDecimal::min($value, $poolValue)->toScale(4);
                    }
                    $unrecovered = $unrecovered->plus($originalValue->minus($value));
                    $total = $total->plus($value);
                    if ($value->isPositive()) {
                        $movements[] = new MovementInstruction(
                            type: MovementType::LandedCostOut,
                            productId: $movement->product_id,
                            warehouseId: $movement->warehouse_id,
                            locationId: null,
                            quantity: BigDecimal::zero(),
                            totalValue: $value,
                            reversesMovementId: $movement->id,
                            field: 'lines.'.count($movements),
                        );
                    }
                }
            }

            $stockPosting = null;
            if ($movements !== []) {
                $stockPosting = $this->ledger->post(new PostingInstruction(
                    organizationId: $calculation->organization_id,
                    warehouseId: $shipment->destination_warehouse_id,
                    type: PostingType::Reversal,
                    source: $calculation,
                    referenceNumber: $reversalNumber,
                    transactionDate: BusinessDates::today($calculation->organization_id),
                    postedBy: (int) $actor->getAuthIdentifier(),
                    movements: $movements,
                    reversesPostingId: $original->stock_posting_id,
                    notes: mb_substr("Reversal of landed cost {$calculation->number}: {$reason}", 0, 500),
                ));
            }

            $posting = new ImportLandedCostPosting([
                'import_landed_cost_calculation_id' => $calculation->id,
                'kind' => 'reversal',
                'number' => $reversalNumber,
                'stock_posting_id' => $stockPosting?->id,
                'total_value' => (string) $total->toScale(4),
                'unabsorbed_value' => (string) $unrecovered->toScale(4),
                'reason' => $reason,
            ]);
            $posting->organization_id = $calculation->organization_id;
            $posting->posted_by = (int) $actor->getAuthIdentifier();
            $posting->save();

            ImportShipmentCost::query()->where('landed_cost_calculation_id', $calculation->id)->update(['landed_cost_calculation_id' => null]);
            $calculation->status = CalculationStatus::Reversed;
            $calculation->status_reason = $reason;
            $calculation->reversed_by = (int) $actor->getAuthIdentifier();
            $calculation->reversed_at = now();
            $calculation->save();

            $this->history->record($shipment, 'landed_cost_reversed', null, null, $reversalNumber, (int) $actor->getAuthIdentifier());
            $this->audit->record('landed_cost.reversed', 'imports', $calculation, [], ['reversal' => $reversalNumber, 'reversed_value' => (string) $total->toScale(4), 'unrecovered' => (string) $unrecovered->toScale(4), 'reason' => $reason]);

            return $calculation;
        }, attempts: 3);
    }

    /**
     * What stops a calculation from being submitted or approved, and what the
     * reviewer should look at. Read live, so it reflects the charges today.
     *
     * @return array{blockers: list<array{code: string, message: string}>, warnings: list<array{code: string, message: string}>}
     */
    public function readiness(ImportLandedCostCalculation $calculation): array
    {
        return ['blockers' => $this->blockers($calculation), 'warnings' => $this->warnings($calculation)];
    }

    // --- internals -------------------------------------------------------------------------------

    private function lock(ImportLandedCostCalculation $calculation): ImportLandedCostCalculation
    {
        return ImportLandedCostCalculation::query()->lockForUpdate()->findOrFail($calculation->id);
    }

    /**
     * Rebuilds lines, allocations and snapshot from the shipment as it is now.
     */
    private function rebuild(ImportLandedCostCalculation $calculation, ImportShipment $shipment): void
    {
        $base = $calculation->currency_code;
        $shipment->load(['items.orderLine', 'orderLinks']);
        if ($shipment->items->isEmpty()) {
            throw new BusinessRuleViolation('The shipment has no items.', 'NO_SHIPMENT_ITEMS');
        }

        // Release this calculation's charges, then take every active unallocated one.
        ImportShipmentCost::query()->where('landed_cost_calculation_id', $calculation->id)->update(['landed_cost_calculation_id' => null]);
        $costs = ImportShipmentCost::query()->with('category')
            ->where('import_shipment_id', $shipment->id)->where('status', CostStatus::Active->value)
            ->whereNull('landed_cost_calculation_id')->orderBy('id')->lockForUpdate()->get();
        if ($costs->isEmpty()) {
            throw new BusinessRuleViolation('There are no unallocated charges to include. Record the shipment\'s charges first.', 'NO_COSTS_TO_ALLOCATE');
        }

        $rates = $shipment->orderLinks->keyBy('purchase_order_id');
        $items = [];
        $itemSnapshots = [];
        $itemIdByUlid = [];
        foreach ($shipment->items as $item) {
            $link = $rates->get($item->orderLine->purchase_order_id);
            $rate = $item->currency_code === $base ? '1.00000000' : ($link?->exchange_rate);
            if ($rate === null) {
                throw new BusinessRuleViolation("Item {$item->part_number} is priced in {$item->currency_code} but its purchase order has no exchange-rate snapshot on this shipment.", 'MISSING_EXCHANGE_RATE');
            }
            // Same conversion the goods receipt uses to value stock: unit price x rate at 4 decimals, then x quantity.
            $unitBase = BigDecimal::of($item->unit_price)->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp);
            $purchaseCost = CostCalculator::extend(BigDecimal::of($item->quantity_shipped), $unitBase);
            $items[] = [
                'id' => $item->id,
                'quantity' => $item->quantity_shipped,
                'purchase_cost' => (string) $purchaseCost,
                'weight' => $item->weight_kg,
                'volume' => $item->volume_cbm,
            ];
            $itemIdByUlid[$item->ulid] = $item->id;
            $itemSnapshots[] = [
                'id' => $item->ulid, 'part_number' => $item->part_number, 'quantity' => $item->quantity_shipped, 'currency' => $item->currency_code,
                'unit_price' => $item->unit_price, 'exchange_rate' => $rate, 'unit_price_base' => (string) $unitBase, 'purchase_cost' => (string) $purchaseCost,
                'weight_kg' => $item->weight_kg, 'volume_cbm' => $item->volume_cbm,
            ];
        }

        $inputs = [];
        $costSnapshots = [];
        foreach ($costs as $cost) {
            $manual = null;
            if ($cost->manual_allocations !== null) {
                $manual = [];
                foreach ($cost->manual_allocations as $ulid => $amount) {
                    if (isset($itemIdByUlid[$ulid])) {
                        $manual[$itemIdByUlid[$ulid]] = $amount;
                    }
                }
            }
            $inputs[] = [
                'id' => $cost->id, 'base_amount' => $cost->base_amount, 'method' => $cost->allocation_method,
                'class' => $cost->capitalization_class, 'group' => $cost->category->cost_group, 'manual' => $manual,
            ];
            $costSnapshots[] = [
                'id' => $cost->ulid, 'description' => $cost->description, 'category' => $cost->category->code, 'group' => $cost->category->cost_group->value,
                'class' => $cost->capitalization_class->value, 'method' => $cost->allocation_method->value, 'amount' => $cost->amount,
                'currency' => $cost->currency_code, 'exchange_rate' => $cost->exchange_rate, 'base_amount' => $cost->base_amount,
                'is_estimate' => $cost->is_estimate, 'reviewed' => $cost->isReviewed(), 'assessment_reference' => $cost->assessment_reference,
                'manual' => $cost->manual_allocations,
            ];
        }

        $result = $this->calculator->calculate($items, $inputs);

        ImportCostAllocation::query()->where('import_landed_cost_calculation_id', $calculation->id)->delete();
        ImportLandedCostLine::query()->where('import_landed_cost_calculation_id', $calculation->id)->delete();

        $itemModels = $shipment->items->keyBy('id');
        foreach ($result['lines'] as $itemId => $line) {
            $row = new ImportLandedCostLine([
                'import_landed_cost_calculation_id' => $calculation->id,
                'import_shipment_item_id' => $itemId,
                'product_id' => $itemModels->get($itemId)->product_id,
                'quantity' => (string) $line['quantity']->toScale(4),
                'purchase_cost' => (string) $line['purchase_cost'],
                'allocated_freight' => (string) $line['freight'],
                'allocated_customs' => (string) $line['customs'],
                'allocated_insurance' => (string) $line['insurance'],
                'allocated_other' => (string) $line['other'],
                'allocated_total' => (string) $line['allocated_total'],
                'excluded_total' => (string) $line['excluded_total'],
                'total_landed_cost' => (string) $line['total_landed_cost'],
                'landed_unit_cost' => (string) $line['landed_unit_cost'],
            ]);
            $row->save();
        }
        foreach ($result['allocations'] as $allocation) {
            (new ImportCostAllocation([
                'import_landed_cost_calculation_id' => $calculation->id,
                'import_shipment_cost_id' => $allocation['cost_id'],
                'import_shipment_item_id' => $allocation['item_id'],
                'method' => $allocation['method'],
                'basis_value' => (string) $allocation['basis'],
                'amount' => (string) $allocation['amount'],
                'rounding_adjustment' => (string) $allocation['rounding'],
                'capitalized' => $allocation['capitalized'],
            ]))->save();
        }

        // Reconciliation: every charge must be allocated to the cent, to the 4th decimal.
        foreach ($costs as $cost) {
            $sum = (string) ImportCostAllocation::query()->where('import_landed_cost_calculation_id', $calculation->id)->where('import_shipment_cost_id', $cost->id)->sum('amount');
            if (! BigDecimal::of($sum)->isEqualTo($cost->base_amount)) {
                throw new BusinessRuleViolation("Allocation of {$cost->description} does not reconcile ({$sum} of {$cost->base_amount}).", 'ALLOCATION_RECONCILIATION_FAILED');
            }
        }

        ImportShipmentCost::query()->whereIn('id', $costs->pluck('id'))->update(['landed_cost_calculation_id' => $calculation->id]);

        $calculation->purchase_total = (string) $result['totals']['purchase'];
        $calculation->capitalized_total = (string) $result['totals']['capitalized'];
        $calculation->excluded_total = (string) $result['totals']['excluded'];
        $calculation->rounding_total = (string) $result['totals']['rounding'];
        $calculation->snapshot = [
            'calculator' => 'v1', 'base_currency' => $base, 'generated_at' => now()->toIso8601String(),
            'items' => $itemSnapshots, 'costs' => $costSnapshots,
        ];
        $calculation->save();
        $calculation->warnings = $this->warnings($calculation);
        $calculation->save();
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    private function blockers(ImportLandedCostCalculation $calculation): array
    {
        $blockers = [];
        $costs = ImportShipmentCost::query()->where('landed_cost_calculation_id', $calculation->id)->get();
        foreach ($costs as $cost) {
            if (! $cost->isReviewed()) {
                $blockers[] = ['code' => 'UNREVIEWED_CLASSIFICATION', 'message' => "Review the classification of \"{$cost->description}\""];
            }
        }
        if ($costs->isEmpty()) {
            $blockers[] = ['code' => 'NO_COSTS', 'message' => 'The calculation holds no charges'];
        }

        return $blockers;
    }

    /**
     * @return list<array{code: string, message: string}>
     */
    private function warnings(ImportLandedCostCalculation $calculation): array
    {
        $warnings = [];
        $shipment = ImportShipment::query()->with(['items', 'orderLinks', 'invoiceLinks.invoice', 'invoiceLinks.rate'])->findOrFail($calculation->import_shipment_id);
        $costs = ImportShipmentCost::query()->with('category')->where('landed_cost_calculation_id', $calculation->id)->get();

        foreach ($costs as $cost) {
            if ($cost->is_estimate) {
                $warnings[] = ['code' => 'ESTIMATED_COST', 'message' => "\"{$cost->description}\" is an estimate, not a confirmed or assessed amount"];
            }
            if ($cost->category->cost_group === CostGroup::Customs && ! $cost->is_estimate && $cost->assessment_reference === null
                && ! ImportAttachment::query()->where('import_shipment_cost_id', $cost->id)->whereNull('removed_at')->exists()) {
                $warnings[] = ['code' => 'MISSING_DOCUMENT', 'message' => "\"{$cost->description}\" has no assessment reference or supporting document"];
            }
        }

        $others = ImportShipmentCost::query()->where('import_shipment_id', $shipment->id)->where('status', CostStatus::Active->value)
            ->whereNull('landed_cost_calculation_id')->count();
        if ($others > 0) {
            $warnings[] = ['code' => 'UNALLOCATED_COST', 'message' => "{$others} active charge(s) are not in this calculation (added later or held elsewhere); recalculate to include them"];
        }

        $received = $this->receiving->quantities($shipment);
        $outstanding = collect($received)->filter(fn (array $row) => BigDecimal::of($row['outstanding'])->isPositive())->count();
        if ($outstanding > 0) {
            $warnings[] = ['code' => 'OUTSTANDING_RECEIPT', 'message' => "{$outstanding} item(s) are not fully received; the allocation for goods not yet received is not posted to inventory value"];
        }

        $orderRates = $shipment->orderLinks->whereNotNull('exchange_rate');
        foreach ($shipment->invoiceLinks as $invoiceLink) {
            $poRate = $orderRates->firstWhere('currency_code', $invoiceLink->currency_code);
            if ($poRate !== null && $invoiceLink->exchange_rate !== null && ! BigDecimal::of($poRate->exchange_rate)->isEqualTo($invoiceLink->exchange_rate)) {
                $warnings[] = [
                    'code' => 'RATE_DIFFERENCE',
                    'message' => "Invoice {$invoiceLink->invoice->internal_reference} uses {$invoiceLink->exchange_rate} but the purchase order rate is {$poRate->exchange_rate}; the difference is reported, not posted",
                ];
            }
        }

        return $warnings;
    }

    /**
     * @return array<string, string>
     */
    private function totalsSnapshot(ImportLandedCostCalculation $calculation): array
    {
        return [
            'status' => $calculation->status->value, 'purchase_total' => $calculation->purchase_total,
            'capitalized_total' => $calculation->capitalized_total, 'excluded_total' => $calculation->excluded_total, 'rounding_total' => $calculation->rounding_total,
        ];
    }
}
