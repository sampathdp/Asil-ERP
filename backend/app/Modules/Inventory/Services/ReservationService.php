<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of stock_reservations (ADR-052). Reserving earmarks stock; it
 * is not a stock movement and never changes balances or cost pools.
 *
 * available = on hand at the warehouse - outstanding reservations there.
 * Concurrency: availability is read with LOCKING reads (a plain read would use the
 * transaction's repeatable-read snapshot and miss other processes' commits). Every
 * reservation change first locks the product row, the same
 * lock StockLedger::post() takes first, so reservations and postings of one
 * product are serialised. Lock order: document -> document lines -> product ->
 * reservation.
 */
final class ReservationService
{
    /**
     * Available quantity per product id at one warehouse.
     *
     * @param  list<int>  $productIds
     * @return array<int, BigDecimal>
     */
    public function available(int $organizationId, int $warehouseId, array $productIds, bool $forUpdate = false): array
    {
        if ($productIds === []) {
            return [];
        }
        $onHand = StockBalance::query()
            ->where('organization_id', $organizationId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->where(fn ($q) => $q->whereNull('warehouse_location_id')->orWhereNotIn('warehouse_location_id', DB::table('warehouse_locations')->where('is_saleable', false)->select('id')))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity_on_hand) as qty')
            ->when($forUpdate, fn ($q) => $q->lockForUpdate())
            ->pluck('qty', 'product_id');
        $reserved = StockReservation::query()
            ->where('organization_id', $organizationId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->where('status', StockReservation::ACTIVE)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity - quantity_released - quantity_consumed) as qty')
            ->when($forUpdate, fn ($q) => $q->lockForUpdate())
            ->pluck('qty', 'product_id');

        $result = [];
        foreach ($productIds as $id) {
            $free = BigDecimal::of((string) ($onHand[$id] ?? '0'))->minus((string) ($reserved[$id] ?? '0'));
            $result[$id] = $free->isNegative() ? BigDecimal::zero() : $free->toScale(4);
        }

        return $result;
    }

    /**
     * Reserve up to $quantity for one document line, as part of a transaction.
     * Sets the line's total reservation to $quantity if enough is available,
     * otherwise to the most that is (partial). Never over-reserves.
     *
     * @return BigDecimal the quantity now reserved (outstanding) for the line
     */
    public function reserve(Model $source, int $lineId, int $organizationId, int $warehouseId, int $productId, BigDecimal $quantity, ?int $actorId): BigDecimal
    {
        $this->assertInTransaction();
        $this->lockProduct($organizationId, $productId);

        $reservation = StockReservation::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_line_id', $lineId)
            ->lockForUpdate()
            ->first();

        $current = $reservation === null ? BigDecimal::zero() : $reservation->outstanding();
        $missing = $quantity->minus($current);
        if ($missing->isLessThanOrEqualTo(0)) {
            return $current->toScale(4);
        }
        if ($reservation !== null && $reservation->warehouse_id !== $warehouseId) {
            throw new BusinessRuleViolation('The line is already reserved at another warehouse. Release it first.', 'RESERVATION_WAREHOUSE_MISMATCH', status: 409);
        }

        $free = $this->available($organizationId, $warehouseId, [$productId], forUpdate: true)[$productId];
        $grant = $free->isLessThan($missing) ? $free : $missing;
        if ($grant->isLessThanOrEqualTo(0)) {
            return $current->toScale(4);
        }

        if ($reservation === null) {
            $reservation = new StockReservation([
                'source_type' => $source->getMorphClass(),
                'source_id' => (int) $source->getKey(),
                'source_line_id' => $lineId,
                'quantity' => '0.0000',
                'quantity_released' => '0.0000',
                'quantity_consumed' => '0.0000',
                'status' => StockReservation::ACTIVE,
            ]);
            $reservation->forceFill([
                'organization_id' => $organizationId,
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'reserved_by' => $actorId,
            ]);
        }
        $reservation->quantity = (string) BigDecimal::of($reservation->quantity)->plus($grant)->toScale(4);
        $reservation->status = StockReservation::ACTIVE;
        $reservation->save();
        $this->event($reservation, 'reserved', $grant, null, $actorId);

        return $reservation->outstanding()->toScale(4);
    }

    /**
     * Release up to $quantity (null = everything outstanding) of a line.
     *
     * @return BigDecimal quantity released
     */
    public function release(Model $source, int $lineId, ?BigDecimal $quantity, string $reason, ?int $actorId): BigDecimal
    {
        $this->assertInTransaction();
        $peek = StockReservation::query()
            ->where('source_type', $source->getMorphClass())->where('source_line_id', $lineId)->first();
        if ($peek === null) {
            return BigDecimal::zero()->toScale(4);
        }
        $this->lockProduct($peek->organization_id, $peek->product_id);
        $reservation = StockReservation::query()->lockForUpdate()->findOrFail($peek->id);

        $outstanding = $reservation->outstanding();
        $amount = $quantity === null || $quantity->isGreaterThan($outstanding) ? $outstanding : $quantity;
        if ($amount->isLessThanOrEqualTo(0)) {
            return BigDecimal::zero()->toScale(4);
        }
        $reservation->quantity_released = (string) BigDecimal::of($reservation->quantity_released)->plus($amount)->toScale(4);
        if ($reservation->outstanding()->isZero()) {
            $reservation->status = StockReservation::CLOSED;
        }
        $reservation->save();
        $this->event($reservation, 'released', $amount, $reason, $actorId);

        return $amount->toScale(4);
    }

    /**
     * Mark reserved quantity as used by a posted dispatch.
     */
    public function consume(Model $source, int $lineId, BigDecimal $quantity, ?int $actorId): void
    {
        $this->assertInTransaction();
        $reservation = StockReservation::query()
            ->where('source_type', $source->getMorphClass())->where('source_line_id', $lineId)->lockForUpdate()->first();
        if ($reservation === null || $reservation->outstanding()->isLessThan($quantity)) {
            throw new BusinessRuleViolation('The dispatch quantity exceeds the reserved quantity.', 'EXCEEDS_RESERVED', status: 409);
        }
        $reservation->quantity_consumed = (string) BigDecimal::of($reservation->quantity_consumed)->plus($quantity)->toScale(4);
        if ($reservation->outstanding()->isZero()) {
            $reservation->status = StockReservation::CLOSED;
        }
        $reservation->save();
        $this->event($reservation, 'consumed', $quantity, null, $actorId);
    }

    public function outstandingFor(Model $source, int $lineId): BigDecimal
    {
        $reservation = StockReservation::query()
            ->where('source_type', $source->getMorphClass())->where('source_line_id', $lineId)->first();

        return ($reservation?->outstanding() ?? BigDecimal::zero())->toScale(4);
    }

    private function lockProduct(int $organizationId, int $productId): void
    {
        Product::query()->where('organization_id', $organizationId)->whereKey($productId)->lockForUpdate()->firstOrFail();
    }

    private function event(StockReservation $reservation, string $event, BigDecimal $quantity, ?string $reason, ?int $actorId): void
    {
        DB::table('stock_reservation_events')->insert([
            'stock_reservation_id' => $reservation->id,
            'event' => $event,
            'quantity' => (string) $quantity->toScale(4),
            'reason' => $reason,
            'actor_id' => $actorId,
            'created_at' => now(),
        ]);
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Reservations must change inside the transaction that changes the source document.');
        }
    }
}
