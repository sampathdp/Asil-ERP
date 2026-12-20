<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of stock_postings, stock_movements, stock_balances and
 * product_cost_pools. Every module that moves stock (opening stock,
 * adjustments, transfers; later purchasing and sales) posts through here.
 *
 * Must run inside the caller's transaction, after the caller has locked its
 * source document and allocated any document number. Lock order (deadlock
 * avoidance): document -> document sequence -> products (ascending id) ->
 * cost pools -> balances (ascending warehouse, location, product).
 *
 * Locking the existing product rows first serialises all postings of a
 * product, so creating a missing pool or balance row cannot race.
 *
 * Invariants (checked again by InventoryReconciler):
 *  - a balance equals the sum of its movements and is never negative;
 *  - a pool equals the sum of its pool-affecting movements and is never
 *    negative; its quantity is on-hand stock plus in-transit stock.
 */
final class StockLedger
{
    /**
     * @throws BusinessRuleViolation INSUFFICIENT_STOCK, COST_REQUIRED, MASTER_DATA_INACTIVE, QUANTITY_INVALID
     */
    public function post(PostingInstruction $instruction): StockPosting
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Stock must be posted inside the transaction that changes the source document.');
        }
        if ($instruction->movements === []) {
            throw new LogicException('A stock posting needs at least one movement.');
        }

        $organization = Organization::query()->findOrFail($instruction->organizationId);
        $currency = $organization->base_currency;

        $products = $this->lockProducts($instruction);
        $warehouses = Warehouse::query()
            ->where('organization_id', $instruction->organizationId)
            ->whereIn('id', collect($instruction->movements)->pluck('warehouseId')->push($instruction->warehouseId)->unique()->all())
            ->get()->keyBy('id');
        $locations = WarehouseLocation::query()
            ->whereIn('id', collect($instruction->movements)->pluck('locationId')->filter()->unique()->all())
            ->get()->keyBy('id');

        $this->validate($instruction, $products, $warehouses, $locations);

        $pools = [];
        foreach ($products->keys()->sort()->values() as $productId) {
            $pools[$productId] = $this->lockPool($instruction->organizationId, (int) $productId, $currency);
        }
        $balances = $this->lockBalances($instruction);

        /** @var Warehouse $postingWarehouse */
        $postingWarehouse = $warehouses->get($instruction->warehouseId) ?? throw new LogicException('Unknown posting warehouse.');
        $now = now();
        $transactionDate = Carbon::parse($instruction->transactionDate)->startOfDay();

        $posting = new StockPosting;
        $posting->organization_id = $instruction->organizationId;
        $posting->branch_id = $postingWarehouse->branch_id;
        $posting->warehouse_id = $postingWarehouse->id;
        $posting->posting_type = $instruction->type;
        $posting->source_type = $instruction->source->getMorphClass();
        $posting->source_id = (int) $instruction->source->getKey();
        $posting->source_ulid = (string) $instruction->source->getAttribute('ulid');
        $posting->reference_number = $instruction->referenceNumber;
        $posting->transaction_date = $transactionDate;
        $posting->posted_by = $instruction->postedBy;
        $posting->posted_at = $now;
        $posting->reverses_posting_id = $instruction->reversesPostingId;
        $posting->notes = $instruction->notes;
        $posting->save();

        foreach ($instruction->movements as $line) {
            /** @var Product $product */
            $product = $products->get($line->productId);
            /** @var Warehouse $warehouse */
            $warehouse = $warehouses->get($line->warehouseId);
            $pool = $pools[$line->productId];
            if ($line->type->isValueOnly()) {
                $this->postValueOnly($posting, $instruction, $line, $product, $warehouse, $pool, $currency, $now, $transactionDate);

                continue;
            }
            $balance = $line->type->affectsBalance() ? $balances[$this->balanceKey($line)] : null;

            $poolQuantity = BigDecimal::of($pool->quantity);
            $poolValue = BigDecimal::of($pool->total_value);
            $quantity = $line->quantity;

            if (! $line->type->isInbound()) {
                $available = $balance !== null ? BigDecimal::of($balance->quantity_on_hand) : $poolQuantity;
                if ($available->isLessThan($quantity) || $poolQuantity->isLessThan($quantity)) {
                    throw new BusinessRuleViolation(
                        "Not enough stock of {$product->part_number}: {$this->format($available)} available, {$this->format($quantity)} needed.",
                        'INSUFFICIENT_STOCK',
                        ["{$line->field}.quantity" => ["Only {$this->format($available)} {$product->unit->code} available."]],
                    );
                }
            }

            $value = $this->value($line, $product, $poolQuantity, $poolValue);
            // A given inbound cost is recorded as entered; otherwise the
            // recorded unit cost is the value per unit actually posted.
            $givenCost = $line->type->isInbound() && $line->totalValue === null
                && ! ($line->useAverageCost && $poolQuantity->isPositive());
            $unitCost = $givenCost && $line->unitCost !== null
                ? $line->unitCost->toScale(CostCalculator::SCALE)
                : CostCalculator::unitCost($value, $quantity);

            if ($line->type->affectsCostPool()) {
                $poolQuantity = $line->type->isInbound() ? $poolQuantity->plus($quantity) : $poolQuantity->minus($quantity);
                $poolValue = $line->type->isInbound() ? $poolValue->plus($value) : $poolValue->minus($value);
                if ($poolQuantity->isZero()) {
                    $poolValue = BigDecimal::zero();
                }
            }

            $balanceAfter = null;
            if ($balance !== null) {
                $balanceAfter = $line->type->isInbound()
                    ? BigDecimal::of($balance->quantity_on_hand)->plus($quantity)
                    : BigDecimal::of($balance->quantity_on_hand)->minus($quantity);
            }

            $movement = new StockMovement;
            $movement->organization_id = $instruction->organizationId;
            $movement->branch_id = $warehouse->branch_id;
            $movement->stock_posting_id = $posting->id;
            $movement->product_id = $product->id;
            $movement->warehouse_id = $warehouse->id;
            $movement->warehouse_location_id = $line->locationId;
            $movement->unit_of_measure_id = $product->unit_of_measure_id;
            $movement->movement_type = $line->type;
            $movement->quantity_in = $line->type->isInbound() ? $this->store($quantity) : '0.0000';
            $movement->quantity_out = $line->type->isInbound() ? '0.0000' : $this->store($quantity);
            $movement->unit_cost = $this->store($unitCost);
            $movement->total_value = $this->store($value);
            $movement->currency_code = $currency;
            $movement->balance_quantity_after = $balanceAfter === null ? null : $this->store($balanceAfter);
            $movement->pool_quantity_after = $this->store($poolQuantity);
            $movement->pool_value_after = $this->store($poolValue);
            $movement->reverses_movement_id = $line->reversesMovementId;
            $movement->source_line_ulid = $line->sourceLineUlid;
            $movement->reference_number = $instruction->referenceNumber;
            $movement->transaction_date = $transactionDate;
            $movement->posted_by = $instruction->postedBy;
            $movement->posted_at = $now;
            $movement->save();

            $pool->quantity = $this->store($poolQuantity);
            $pool->total_value = $this->store($poolValue);
            $pool->last_movement_id = $movement->id;

            if ($balance !== null) {
                $balance->quantity_on_hand = $this->store($balanceAfter);
                $balance->last_movement_id = $movement->id;
            }
        }

        foreach ($pools as $pool) {
            $pool->save();
        }
        foreach ($balances as $balance) {
            $balance->save();
        }

        return $posting;
    }

    /**
     * @return Collection<int, Product>
     */
    private function lockProducts(PostingInstruction $instruction): Collection
    {
        $ids = collect($instruction->movements)->pluck('productId')->unique()->sort()->values()->all();

        $products = Product::query()
            ->where('organization_id', $instruction->organizationId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($products->count() !== count($ids)) {
            throw new LogicException('A stock movement refers to a product of another organisation.');
        }

        $products->load('unit');

        return $products;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, Warehouse>  $warehouses
     * @param  Collection<int, WarehouseLocation>  $locations
     */
    private function validate(PostingInstruction $instruction, Collection $products, Collection $warehouses, Collection $locations): void
    {
        foreach ($instruction->movements as $line) {
            /** @var Product $product */
            $product = $products->get($line->productId);
            $warehouse = $warehouses->get($line->warehouseId) ?? throw new LogicException('A stock movement refers to a warehouse of another organisation.');
            $location = $line->locationId === null ? null : $locations->get($line->locationId);

            if ($line->locationId !== null && ($location === null || $location->warehouse_id !== $warehouse->id)) {
                throw new LogicException('A stock movement refers to a location of another warehouse.');
            }

            if ($line->type->isValueOnly()) {
                if (! $line->quantity->isZero() || $line->totalValue === null || ! $line->totalValue->isPositive()) {
                    throw new LogicException('A value-only movement carries a positive total value and no quantity.');
                }

                continue;
            }

            $quantity = $line->quantity;
            if (! $quantity->isPositive() || $quantity->strippedOfTrailingZeros()->getScale() > CostCalculator::SCALE) {
                throw new BusinessRuleViolation('Quantities must be greater than zero with at most 4 decimals.', 'QUANTITY_INVALID', [
                    "{$line->field}.quantity" => ['Enter a quantity greater than zero with at most 4 decimals.'],
                ]);
            }
            if (! $product->unit->allows_decimal && $quantity->getFractionalPart()->isZero() === false) {
                throw new BusinessRuleViolation("Quantities of {$product->part_number} must be whole {$product->unit->name}.", 'QUANTITY_INVALID', [
                    "{$line->field}.quantity" => ["Quantities in {$product->unit->name} must be whole numbers."],
                ]);
            }

            if ($line->type->requiresActiveProduct() && ! $product->is_active) {
                throw new BusinessRuleViolation("{$product->part_number} is inactive; stock cannot be added to it.", 'MASTER_DATA_INACTIVE', [
                    "{$line->field}.product_id" => ['The product is inactive.'],
                ]);
            }
            if ($line->type->requiresActiveWarehouse()) {
                if (! $warehouse->is_active) {
                    throw new BusinessRuleViolation("Warehouse {$warehouse->code} is inactive; stock cannot be added to it.", 'MASTER_DATA_INACTIVE');
                }
                if ($location !== null && ! $location->is_active) {
                    throw new BusinessRuleViolation("Location {$location->code} is inactive; stock cannot be added to it.", 'MASTER_DATA_INACTIVE', [
                        "{$line->field}.location_id" => ['The location is inactive.'],
                    ]);
                }
            }
        }
    }

    /**
     * Value-only movement (ADR-048): changes the product's cost pool value
     * and nothing else. No quantity, no warehouse balance. Adding value needs
     * stock in the pool to carry it; removing value never exceeds the pool.
     */
    private function postValueOnly(
        StockPosting $posting,
        PostingInstruction $instruction,
        MovementInstruction $line,
        Product $product,
        Warehouse $warehouse,
        ProductCostPool $pool,
        string $currency,
        Carbon $now,
        Carbon $transactionDate,
    ): void {
        $poolQuantity = BigDecimal::of($pool->quantity);
        $poolValue = BigDecimal::of($pool->total_value);
        $value = ($line->totalValue ?? throw new LogicException('Missing value.'))->toScale(CostCalculator::SCALE);

        if ($line->type === MovementType::LandedCostIn) {
            if (! $poolQuantity->isPositive()) {
                throw new BusinessRuleViolation("{$product->part_number} has no stock to carry the landed cost.", 'NO_STOCK_TO_ABSORB', [
                    "{$line->field}.product_id" => ['There is no stock of this product.'],
                ]);
            }
            $poolValue = $poolValue->plus($value);
        } else {
            if ($value->isGreaterThan($poolValue)) {
                throw new BusinessRuleViolation("The cost pool of {$product->part_number} holds less value than the adjustment removes.", 'POOL_VALUE_TOO_LOW');
            }
            $poolValue = $poolValue->minus($value);
        }

        $movement = new StockMovement;
        $movement->organization_id = $instruction->organizationId;
        $movement->branch_id = $warehouse->branch_id;
        $movement->stock_posting_id = $posting->id;
        $movement->product_id = $product->id;
        $movement->warehouse_id = $warehouse->id;
        $movement->warehouse_location_id = null;
        $movement->unit_of_measure_id = $product->unit_of_measure_id;
        $movement->movement_type = $line->type;
        $movement->quantity_in = '0.0000';
        $movement->quantity_out = '0.0000';
        $movement->unit_cost = '0.0000';
        $movement->total_value = $this->store($value);
        $movement->currency_code = $currency;
        $movement->balance_quantity_after = null;
        $movement->pool_quantity_after = $this->store($poolQuantity);
        $movement->pool_value_after = $this->store($poolValue);
        $movement->reverses_movement_id = $line->reversesMovementId;
        $movement->source_line_ulid = $line->sourceLineUlid;
        $movement->reference_number = $instruction->referenceNumber;
        $movement->transaction_date = $transactionDate;
        $movement->posted_by = $instruction->postedBy;
        $movement->posted_at = $now;
        $movement->save();

        $pool->total_value = $this->store($poolValue);
        $pool->last_movement_id = $movement->id;
    }

    private function value(MovementInstruction $line, Product $product, BigDecimal $poolQuantity, BigDecimal $poolValue): BigDecimal
    {
        if ($line->type->isInbound()) {
            if ($line->totalValue !== null) {
                return $line->totalValue->toScale(CostCalculator::SCALE);
            }
            if ($line->useAverageCost && $poolQuantity->isPositive()) {
                return $this->proportional($line->quantity, $poolQuantity, $poolValue);
            }
            if ($line->unitCost === null) {
                throw new BusinessRuleViolation(
                    "{$product->part_number} has no stock and therefore no average cost: enter a unit cost.",
                    'COST_REQUIRED',
                    ["{$line->field}.unit_cost" => ['A unit cost is required.']],
                );
            }

            return CostCalculator::extend($line->quantity, $line->unitCost);
        }

        if (! $line->type->affectsCostPool()) {
            // Stock moving between warehouses carries its share of the pool value.
            return $this->proportional($line->quantity, $poolQuantity, $poolValue);
        }

        if ($line->unitCost !== null) {
            // Outbound at a known cost (transfer shortage at dispatch cost), never
            // more than the pool holds and taking the remainder when it empties.
            if ($line->quantity->isGreaterThanOrEqualTo($poolQuantity)) {
                return $poolValue->toScale(CostCalculator::SCALE);
            }

            return BigDecimal::min(CostCalculator::extend($line->quantity, $line->unitCost), $poolValue)->toScale(CostCalculator::SCALE);
        }

        return CostCalculator::outboundValue($line->quantity, $poolQuantity, $poolValue);
    }

    /**
     * quantity x (pool value / pool quantity), computed in one division.
     */
    private function proportional(BigDecimal $quantity, BigDecimal $poolQuantity, BigDecimal $poolValue): BigDecimal
    {
        if (! $poolQuantity->isPositive()) {
            return BigDecimal::zero()->toScale(CostCalculator::SCALE);
        }

        return $quantity->multipliedBy($poolValue)->dividedBy($poolQuantity, CostCalculator::SCALE, RoundingMode::HalfUp);
    }

    private function lockPool(int $organizationId, int $productId, string $currency): ProductCostPool
    {
        $pool = ProductCostPool::query()->where('product_id', $productId)->lockForUpdate()->first();

        if ($pool === null) {
            $pool = new ProductCostPool;
            $pool->organization_id = $organizationId;
            $pool->product_id = $productId;
            $pool->quantity = '0.0000';
            $pool->total_value = '0.0000';
            $pool->currency_code = $currency;
            $pool->save();
        }

        return $pool;
    }

    /**
     * @return array<string, StockBalance>
     */
    private function lockBalances(PostingInstruction $instruction): array
    {
        $keys = [];
        foreach ($instruction->movements as $line) {
            if ($line->type->affectsBalance()) {
                $keys[$this->balanceKey($line)] = [$line->warehouseId, $line->locationId ?? 0, $line->productId];
            }
        }
        uasort($keys, fn (array $a, array $b) => $a <=> $b);

        $balances = [];
        foreach ($keys as $key => [$warehouseId, $locationKey, $productId]) {
            $balance = StockBalance::query()
                ->where('warehouse_id', $warehouseId)
                ->where('location_key', $locationKey)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            if ($balance === null) {
                $balance = new StockBalance;
                $balance->organization_id = $instruction->organizationId;
                $balance->warehouse_id = $warehouseId;
                $balance->warehouse_location_id = $locationKey === 0 ? null : $locationKey;
                $balance->product_id = $productId;
                $balance->quantity_on_hand = '0.0000';
                $balance->save();
            }

            $balances[$key] = $balance;
        }

        return $balances;
    }

    private function balanceKey(MovementInstruction $line): string
    {
        return $line->warehouseId.':'.($line->locationId ?? 0).':'.$line->productId;
    }

    private function store(BigDecimal $value): string
    {
        return (string) $value->toScale(CostCalculator::SCALE);
    }

    private function format(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }
}
