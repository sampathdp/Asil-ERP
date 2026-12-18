<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\AdjustmentDirection;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Enums\StockAdjustmentStatus;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockAdjustmentLine;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\PostingReverser;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Services\DocumentNumberGenerator;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock adjustments: draft -> submitted -> approved = posted (one
 * transaction) -> reversed. Rejected adjustments can be corrected and
 * resubmitted.
 *
 * Rules: the warehouse must be active to start one; lines change only while
 * draft/rejected (the adjustment row is locked); one line per product and
 * location; increases need an active product and location; a unit cost may be
 * entered only for increases and is used only when the product has no stock
 * at all (decision B7); "other" needs a note (B14); the approver must not be
 * the creator (B8); the transaction date is not in the future (B13).
 */
final class ManageStockAdjustments
{
    public function __construct(
        private readonly StockLedger $ledger,
        private readonly PostingReverser $reverser,
        private readonly DocumentNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    public function create(OrganizationMember $actor, Warehouse $warehouse, string $transactionDate, AdjustmentReason $reason, ?string $notes): StockAdjustment
    {
        return DB::transaction(function () use ($actor, $warehouse, $transactionDate, $reason, $notes): StockAdjustment {
            $warehouse = Warehouse::query()->lockForUpdate()->findOrFail($warehouse->id);
            if (! $warehouse->is_active) {
                throw ValidationException::withMessages(['warehouse_id' => 'Stock can only be adjusted in an active warehouse.']);
            }
            BusinessDates::assertNotFuture($warehouse->organization_id, $transactionDate);
            $this->assertNote($reason, $notes);

            $adjustment = new StockAdjustment(['transaction_date' => $transactionDate, 'reason' => $reason, 'notes' => $notes]);
            $adjustment->organization_id = $warehouse->organization_id;
            $adjustment->warehouse_id = $warehouse->id;
            $adjustment->status = StockAdjustmentStatus::Draft;
            $adjustment->created_by = (int) $actor->getAuthIdentifier();
            $adjustment->number = $this->numbers->next(Organization::query()->findOrFail($warehouse->organization_id), DocumentType::StockAdjustment);
            $adjustment->save();

            $this->audit->record('stock_adjustment.created', 'inventory', $adjustment, [], [
                'number' => $adjustment->number,
                'warehouse' => $warehouse->code,
                'transaction_date' => $transactionDate,
                'reason' => $reason->value,
                'notes' => $notes,
            ]);

            return $adjustment;
        });
    }

    public function update(StockAdjustment $adjustment, string $transactionDate, AdjustmentReason $reason, ?string $notes): StockAdjustment
    {
        return DB::transaction(function () use ($adjustment, $transactionDate, $reason, $notes): StockAdjustment {
            $adjustment = $this->lockEditable($adjustment);
            BusinessDates::assertNotFuture($adjustment->organization_id, $transactionDate);
            $this->assertNote($reason, $notes);

            $adjustment->fill(['transaction_date' => $transactionDate, 'reason' => $reason, 'notes' => $notes])->save();
            $this->audit->recordUpdate('stock_adjustment.updated', 'inventory', $adjustment);

            return $adjustment;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function addLine(StockAdjustment $adjustment, array $validated): StockAdjustmentLine
    {
        return DB::transaction(function () use ($adjustment, $validated): StockAdjustmentLine {
            $adjustment = $this->lockEditable($adjustment);
            $line = new StockAdjustmentLine;
            $line->stock_adjustment_id = $adjustment->id;
            $this->applyLine($adjustment, $line, $validated);
            $line->save();

            $this->audit->record('stock_adjustment.line_added', 'inventory', $adjustment, [], $this->snapshot($line));

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateLine(StockAdjustment $adjustment, StockAdjustmentLine $line, array $validated): StockAdjustmentLine
    {
        return DB::transaction(function () use ($adjustment, $line, $validated): StockAdjustmentLine {
            $adjustment = $this->lockEditable($adjustment);
            $line = StockAdjustmentLine::query()->lockForUpdate()->findOrFail($line->id);
            $before = $this->snapshot($line);
            $this->applyLine($adjustment, $line, $validated);
            $line->save();

            $this->audit->record('stock_adjustment.line_updated', 'inventory', $adjustment, $before, $this->snapshot($line));

            return $line;
        });
    }

    public function removeLine(StockAdjustment $adjustment, StockAdjustmentLine $line): void
    {
        DB::transaction(function () use ($adjustment, $line): void {
            $adjustment = $this->lockEditable($adjustment);
            $line = StockAdjustmentLine::query()->lockForUpdate()->findOrFail($line->id);
            $before = $this->snapshot($line);
            $line->delete();

            $this->audit->record('stock_adjustment.line_removed', 'inventory', $adjustment, $before, []);
        });
    }

    public function submit(OrganizationMember $actor, StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment): StockAdjustment {
            $adjustment = StockAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            $adjustment->status->assertCanTransitionTo(StockAdjustmentStatus::Submitted);
            if (! $adjustment->lines()->exists()) {
                throw new BusinessRuleViolation('Add at least one line before submitting.', 'ADJUSTMENT_EMPTY');
            }

            $adjustment->status = StockAdjustmentStatus::Submitted;
            $adjustment->status_reason = null;
            $adjustment->submitted_by = (int) $actor->getAuthIdentifier();
            $adjustment->submitted_at = now();
            $adjustment->save();

            $this->audit->recordUpdate('stock_adjustment.submitted', 'inventory', $adjustment, ['lines' => $adjustment->lines()->count()]);

            return $adjustment;
        });
    }

    public function cancel(OrganizationMember $actor, StockAdjustment $adjustment, ?string $reason): StockAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment, $reason): StockAdjustment {
            $adjustment = StockAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            $adjustment->status->assertCanTransitionTo(StockAdjustmentStatus::Cancelled);

            $adjustment->status = StockAdjustmentStatus::Cancelled;
            $adjustment->status_reason = $reason;
            $adjustment->cancelled_by = (int) $actor->getAuthIdentifier();
            $adjustment->cancelled_at = now();
            $adjustment->save();

            $this->audit->recordUpdate('stock_adjustment.cancelled', 'inventory', $adjustment, ['reason' => $reason]);

            return $adjustment;
        });
    }

    public function reject(OrganizationMember $actor, StockAdjustment $adjustment, string $reason): StockAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment, $reason): StockAdjustment {
            $adjustment = StockAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            $adjustment->status->assertCanTransitionTo(StockAdjustmentStatus::Rejected);

            $adjustment->status = StockAdjustmentStatus::Rejected;
            $adjustment->status_reason = $reason;
            $adjustment->rejected_by = (int) $actor->getAuthIdentifier();
            $adjustment->rejected_at = now();
            $adjustment->save();

            $this->audit->recordUpdate('stock_adjustment.rejected', 'inventory', $adjustment, ['reason' => $reason]);

            return $adjustment;
        });
    }

    /**
     * Approval posts the stock change in the same transaction (decision B8).
     */
    public function approve(OrganizationMember $actor, StockAdjustment $adjustment): StockAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment): StockAdjustment {
            $adjustment = StockAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->status === StockAdjustmentStatus::Posted || $adjustment->status === StockAdjustmentStatus::Reversed) {
                throw new BusinessRuleViolation('This adjustment has already been approved and posted.', 'ADJUSTMENT_ALREADY_POSTED');
            }
            $adjustment->status->assertCanTransitionTo(StockAdjustmentStatus::Posted);

            $actorId = (int) $actor->getAuthIdentifier();
            if ($adjustment->created_by === $actorId) {
                throw new BusinessRuleViolation('An adjustment must be approved by someone other than the person who created it.', 'SELF_APPROVAL', [], 403);
            }
            BusinessDates::assertNotFuture($adjustment->organization_id, $adjustment->transaction_date->toDateString());

            $movements = [];
            foreach ($adjustment->lines()->orderBy('id')->get() as $index => $line) {
                $increase = $line->direction === AdjustmentDirection::Increase;
                $movements[] = new MovementInstruction(
                    type: $increase ? MovementType::AdjustmentIn : MovementType::AdjustmentOut,
                    productId: $line->product_id,
                    warehouseId: $adjustment->warehouse_id,
                    locationId: $line->warehouse_location_id,
                    quantity: BigDecimal::of($line->quantity),
                    unitCost: $increase && $line->unit_cost !== null ? BigDecimal::of($line->unit_cost) : null,
                    useAverageCost: $increase,
                    sourceLineUlid: $line->ulid,
                    field: "lines.{$index}",
                );
            }

            try {
                $posting = $this->ledger->post(new PostingInstruction(
                    organizationId: $adjustment->organization_id,
                    warehouseId: $adjustment->warehouse_id,
                    type: PostingType::Adjustment,
                    source: $adjustment,
                    referenceNumber: $adjustment->number,
                    transactionDate: $adjustment->transaction_date->toDateString(),
                    postedBy: $actorId,
                    movements: $movements,
                    notes: $adjustment->notes,
                ));
            } catch (BusinessRuleViolation $e) {
                if ($e->errorCode === 'COST_REQUIRED') {
                    throw new BusinessRuleViolation($e->getMessage().' Enter it on the increase line.', 'ADJUSTMENT_COST_REQUIRED', $e->errors);
                }
                throw $e;
            }

            $adjustment->status = StockAdjustmentStatus::Posted;
            $adjustment->status_reason = null;
            $adjustment->approved_by = $actorId;
            $adjustment->approved_at = now();
            $adjustment->stock_posting_id = $posting->id;
            $adjustment->save();

            $this->audit->recordUpdate('stock_adjustment.approved', 'inventory', $adjustment, [
                'posting' => $posting->ulid,
                'lines' => count($movements),
            ]);

            return $adjustment;
        }, attempts: 3);
    }

    public function reverse(OrganizationMember $actor, StockAdjustment $adjustment, string $reason): StockAdjustment
    {
        return DB::transaction(function () use ($actor, $adjustment, $reason): StockAdjustment {
            $adjustment = StockAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($adjustment->status === StockAdjustmentStatus::Reversed) {
                throw new BusinessRuleViolation('This adjustment has already been reversed.', 'ALREADY_REVERSED');
            }
            $adjustment->status->assertCanTransitionTo(StockAdjustmentStatus::Reversed);

            $original = StockPosting::query()->findOrFail($adjustment->stock_posting_id);
            $number = $this->numbers->next(Organization::query()->findOrFail($adjustment->organization_id), DocumentType::StockReversal);
            $reversal = $this->reverser->reverse($original, $adjustment, $number, (int) $actor->getAuthIdentifier(), $reason);

            $adjustment->status = StockAdjustmentStatus::Reversed;
            $adjustment->status_reason = $reason;
            $adjustment->reversed_by = (int) $actor->getAuthIdentifier();
            $adjustment->reversed_at = now();
            $adjustment->reversal_posting_id = $reversal->id;
            $adjustment->save();

            $this->audit->recordUpdate('stock_adjustment.reversed', 'inventory', $adjustment, [
                'reason' => $reason,
                'reversal_posting' => $reversal->ulid,
                'reversal_reference' => $number,
            ]);

            return $adjustment;
        }, attempts: 3);
    }

    private function lockEditable(StockAdjustment $adjustment): StockAdjustment
    {
        $adjustment = StockAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
        if (! $adjustment->status->isEditable()) {
            throw new BusinessRuleViolation('Only draft or rejected adjustments can be changed.', 'ADJUSTMENT_LOCKED');
        }

        return $adjustment;
    }

    private function assertNote(AdjustmentReason $reason, ?string $notes): void
    {
        if ($reason === AdjustmentReason::Other && trim((string) $notes) === '') {
            throw ValidationException::withMessages(['notes' => 'Explain the adjustment when the reason is "Other".']);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function applyLine(StockAdjustment $adjustment, StockAdjustmentLine $line, array $validated): void
    {
        $direction = AdjustmentDirection::from((string) $validated['direction']);
        $increase = $direction === AdjustmentDirection::Increase;

        $product = Product::query()->with('unit')
            ->where('organization_id', $adjustment->organization_id)
            ->where('ulid', (string) $validated['product_id'])
            ->first();
        if ($product === null) {
            throw ValidationException::withMessages(['product_id' => 'The selected product does not exist.']);
        }
        if ($increase && ! $product->is_active) {
            throw ValidationException::withMessages(['product_id' => 'Stock cannot be added to an inactive product.']);
        }

        $locationId = null;
        if (! empty($validated['location_id'])) {
            $location = WarehouseLocation::query()
                ->where('warehouse_id', $adjustment->warehouse_id)
                ->where('ulid', (string) $validated['location_id'])
                ->first();
            if ($location === null || ($increase && ! $location->is_active)) {
                throw ValidationException::withMessages(['location_id' => 'Choose an active location of this warehouse.']);
            }
            $locationId = $location->id;
        }

        $quantity = BigDecimal::of((string) $validated['quantity']);
        if (! $quantity->isPositive()) {
            throw ValidationException::withMessages(['quantity' => 'The quantity must be greater than zero.']);
        }
        if (! $product->unit->allows_decimal && $quantity->getFractionalPart()->isZero() === false) {
            throw ValidationException::withMessages(['quantity' => "Quantities in {$product->unit->name} must be whole numbers."]);
        }

        $unitCost = $validated['unit_cost'] ?? null;
        if ($unitCost !== null && ! $increase) {
            throw ValidationException::withMessages(['unit_cost' => 'A unit cost applies only to increases; decreases leave at the average cost.']);
        }
        if ($unitCost !== null && ! BigDecimal::of((string) $unitCost)->isPositive()) {
            throw ValidationException::withMessages(['unit_cost' => 'The unit cost must be greater than zero.']);
        }

        $duplicate = StockAdjustmentLine::query()
            ->where('stock_adjustment_id', $adjustment->id)
            ->where('product_id', $product->id)
            ->when($locationId === null, fn ($query) => $query->whereNull('warehouse_location_id'), fn ($query) => $query->where('warehouse_location_id', $locationId))
            ->when($line->exists, fn ($query) => $query->whereKeyNot($line->id))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['product_id' => 'This product is already listed for this location. Edit the existing line instead.']);
        }

        $line->product_id = $product->id;
        $line->warehouse_location_id = $locationId;
        $line->direction = $direction;
        $line->quantity = (string) $quantity->toScale(4);
        $line->unit_cost = $unitCost === null ? null : (string) BigDecimal::of((string) $unitCost)->toScale(4);
        $line->currency_code = (string) Organization::query()->whereKey($adjustment->organization_id)->value('base_currency');
        $line->notes = $validated['notes'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(StockAdjustmentLine $line): array
    {
        return [
            'line' => $line->ulid,
            'product_id' => $line->product_id,
            'warehouse_location_id' => $line->warehouse_location_id,
            'direction' => $line->direction->value,
            'quantity' => $line->quantity,
            'unit_cost' => $line->unit_cost,
            'notes' => $line->notes,
        ];
    }
}
