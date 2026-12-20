<?php

namespace App\Modules\Sales\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\PostingReverser;
use App\Modules\Inventory\Services\ReservationService;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Sales\Enums\DispatchStatus;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\Models\SalesDispatchItem;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dispatches. Only POSTING a dispatch moves stock, through StockLedger::post()
 * in the same transaction that consumes the order's reservations and updates
 * its dispatched quantities. Over-dispatch is impossible: each line is bounded
 * by the reserved quantity, re-checked under locks. A posted dispatch is
 * immutable; the only way back is reverse().
 *
 * Lock order: dispatch -> order -> order items -> (ReservationService / StockLedger: products, pools, balances).
 */
final class ManageSalesDispatches
{
    private const SCALE = 4;

    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly ReservationService $reservations,
        private readonly StockLedger $ledger,
        private readonly PostingReverser $reverser,
        private readonly ManageSalesOrders $orders,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Draft dispatch of reserved quantities. Posting is a separate step.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, SalesOrder $order, array $data): SalesDispatch
    {
        $this->numbers->ensureSeries($order->organization_id, DocumentType::SalesDispatch);

        return DB::transaction(function () use ($actor, $order, $data): SalesDispatch {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertDispatchable($order);

            $dispatch = new SalesDispatch;
            $dispatch->organization_id = $order->organization_id;
            $dispatch->number = $this->numbers->next($order->organization_id, DocumentType::SalesDispatch);
            $dispatch->status = DispatchStatus::Draft;
            $dispatch->created_by = (int) $actor->getAuthIdentifier();
            $dispatch->branch_id = $order->branch_id;
            $dispatch->sales_order_id = $order->id;
            $dispatch->customer_id = $order->customer_id;
            $dispatch->sales_representative_id = $order->sales_representative_id;
            $dispatch->warehouse_id = $order->warehouse_id;
            $this->fill($dispatch, $order, $data);
            $dispatch->save();
            $this->replaceItems($dispatch, $order, (array) $data['lines']);

            $this->history->record(SalesDocumentKind::Dispatch, $dispatch, 'created', null, $dispatch->status->value, null, $dispatch->created_by);
            $this->audit->record('sales_dispatch.created', 'sales', $dispatch, [], ['number' => $dispatch->number, 'order' => $order->number]);

            return $dispatch;
        }, attempts: 3);
    }

    /** @param  array<string, mixed>  $data */
    public function update(OrganizationMember $actor, SalesDispatch $dispatch, array $data): SalesDispatch
    {
        return DB::transaction(function () use ($actor, $dispatch, $data): SalesDispatch {
            $dispatch = $this->lock($dispatch);
            if (! $dispatch->status->isEditable()) {
                throw new BusinessRuleViolation('A posted dispatch cannot be changed. Reverse it instead.', 'DISPATCH_LOCKED', status: 409);
            }
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($dispatch->sales_order_id);
            $this->assertDispatchable($order);
            $this->fill($dispatch, $order, $data);
            $dispatch->save();
            $this->replaceItems($dispatch, $order, (array) $data['lines']);
            $this->audit->record('sales_dispatch.updated', 'sales', $dispatch, [], ['number' => $dispatch->number], [], (int) $actor->getAuthIdentifier());

            return $dispatch;
        });
    }

    public function cancel(OrganizationMember $actor, SalesDispatch $dispatch, ?string $reason): SalesDispatch
    {
        return DB::transaction(function () use ($actor, $dispatch, $reason): SalesDispatch {
            $dispatch = $this->lock($dispatch);
            $dispatch->status->assertCanTransitionTo(DispatchStatus::Cancelled);
            $dispatch->status = DispatchStatus::Cancelled;
            $dispatch->status_reason = $reason;
            $dispatch->save();
            $this->history->record(SalesDocumentKind::Dispatch, $dispatch, 'cancelled', DispatchStatus::Draft->value, $dispatch->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('sales_dispatch.cancelled', 'sales', $dispatch, ['reason' => $reason]);

            return $dispatch;
        });
    }

    /** Posts the dispatch: stock out, reservations consumed, order quantities updated, one transaction. */
    public function post(OrganizationMember $actor, SalesDispatch $dispatch): SalesDispatch
    {
        return DB::transaction(function () use ($actor, $dispatch): SalesDispatch {
            $dispatch = $this->lock($dispatch);
            if (in_array($dispatch->status, [DispatchStatus::Posted, DispatchStatus::Reversed], true)) {
                throw new BusinessRuleViolation('This dispatch has already been posted.', 'DISPATCH_ALREADY_POSTED', status: 409);
            }
            $dispatch->status->assertCanTransitionTo(DispatchStatus::Posted);

            $order = SalesOrder::query()->lockForUpdate()->findOrFail($dispatch->sales_order_id);
            $this->assertDispatchable($order);
            if ($order->warehouse_id !== $dispatch->warehouse_id) {
                throw new BusinessRuleViolation('The dispatch warehouse differs from the order warehouse.', 'WRONG_WAREHOUSE', status: 409);
            }
            BusinessDates::assertNotFuture($dispatch->organization_id, $dispatch->dispatch_date->toDateString(), 'dispatch_date');

            $orderItems = SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = SalesDispatchItem::query()->where('sales_dispatch_id', $dispatch->id)->orderBy('line_no')->get();
            $movements = [];
            foreach ($lines as $index => $line) {
                $item = $orderItems->get($line->sales_order_item_id) ?? throw new BusinessRuleViolation('A dispatch line does not belong to the order.', 'LINE_NOT_ON_ORDER');
                $quantity = BigDecimal::of($line->quantity);
                $newDispatched = BigDecimal::of($item->quantity_dispatched)->plus($quantity);
                if ($newDispatched->isGreaterThan($item->quantity_approved)) {
                    throw new BusinessRuleViolation("Dispatching {$item->part_number} would exceed the approved quantity.", 'OVER_DISPATCH', ["lines.{$index}.quantity" => ['Exceeds the approved quantity.']], 409);
                }
                $this->reservations->consume($order, $item->id, $quantity, (int) $actor->getAuthIdentifier());
                $item->quantity_dispatched = (string) $newDispatched->toScale(self::SCALE);
                $item->quantity_reserved = (string) $this->reservations->outstandingFor($order, $item->id);
                $item->save();

                $movements[] = new MovementInstruction(
                    type: MovementType::SalesDispatch,
                    productId: $line->product_id,
                    warehouseId: $dispatch->warehouse_id,
                    locationId: $line->warehouse_location_id,
                    quantity: $quantity,
                    sourceLineUlid: $line->ulid,
                    field: "lines.{$index}",
                );
            }

            $posting = $this->ledger->post(new PostingInstruction(
                organizationId: $dispatch->organization_id,
                warehouseId: $dispatch->warehouse_id,
                type: PostingType::SalesDispatch,
                source: $dispatch,
                referenceNumber: $dispatch->number,
                transactionDate: $dispatch->dispatch_date->toDateString(),
                postedBy: (int) $actor->getAuthIdentifier(),
                movements: $movements,
                notes: mb_substr("Sales dispatch against {$order->number}", 0, 500),
            ));

            // Record the cost basis the ledger used; customer returns are valued from it.
            $byLine = StockMovement::query()->where('stock_posting_id', $posting->id)->get()->keyBy('source_line_ulid');
            foreach ($lines as $line) {
                /** @var StockMovement $movement */
                $movement = $byLine->get($line->ulid);
                $line->stock_movement_id = $movement->id;
                $line->unit_cost = $movement->unit_cost;
                $line->total_cost = $movement->total_value;
                $line->save();
            }

            $dispatch->status = DispatchStatus::Posted;
            $dispatch->posted_by = (int) $actor->getAuthIdentifier();
            $dispatch->posted_at = now();
            $dispatch->stock_posting_id = $posting->id;
            $dispatch->save();

            $from = $order->status->value;
            $this->orders->refreshStatus($order->refresh());
            $this->history->record(SalesDocumentKind::Dispatch, $dispatch, 'posted', DispatchStatus::Draft->value, $dispatch->status->value, null, $dispatch->posted_by);
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'dispatched', $from, $order->status->value, $dispatch->number, $dispatch->posted_by);
            $this->audit->recordUpdate('sales_dispatch.posted', 'sales', $dispatch, ['posting' => $posting->ulid, 'order' => $order->number]);

            return $dispatch;
        }, attempts: 3);
    }

    /**
     * Reverses a posted dispatch: stock returns at exactly its dispatch value, order quantities are restored
     * and the stock is reserved for the order again. Refused once any quantity is invoiced or returned.
     */
    public function reverse(OrganizationMember $actor, SalesDispatch $dispatch, string $reason): SalesDispatch
    {
        $this->numbers->ensureSeries($dispatch->organization_id, DocumentType::StockReversal);

        return DB::transaction(function () use ($actor, $dispatch, $reason): SalesDispatch {
            $dispatch = $this->lock($dispatch);
            if ($dispatch->status === DispatchStatus::Reversed) {
                throw new BusinessRuleViolation('This dispatch has already been reversed.', 'ALREADY_REVERSED', status: 409);
            }
            $dispatch->status->assertCanTransitionTo(DispatchStatus::Reversed);

            $order = SalesOrder::query()->lockForUpdate()->findOrFail($dispatch->sales_order_id);
            $orderItems = SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = SalesDispatchItem::query()->where('sales_dispatch_id', $dispatch->id)->orderBy('id')->lockForUpdate()->get();
            if ($lines->contains(fn (SalesDispatchItem $l) => BigDecimal::of($l->quantity_invoiced)->isPositive())) {
                throw new BusinessRuleViolation('An invoice bills this dispatch. Cancel the invoice first.', 'DISPATCH_INVOICED', status: 409);
            }
            if ($lines->contains(fn (SalesDispatchItem $l) => BigDecimal::of($l->quantity_returned)->isPositive())) {
                throw new BusinessRuleViolation('The customer has returned goods from this dispatch, so it cannot be reversed.', 'DISPATCH_RETURNED', status: 409);
            }

            $original = StockPosting::query()->findOrFail($dispatch->stock_posting_id);
            $number = $this->numbers->next($dispatch->organization_id, DocumentType::StockReversal);
            $reversal = $this->reverser->reverse($original, $dispatch, $number, (int) $actor->getAuthIdentifier(), $reason);

            foreach ($lines as $line) {
                /** @var SalesOrderItem $item */
                $item = $orderItems->get($line->sales_order_item_id);
                $item->quantity_dispatched = (string) BigDecimal::of($item->quantity_dispatched)->minus($line->quantity)->toScale(self::SCALE);
                $item->save();
            }
            // The stock is back; earmark it for the order again (as much as is available).
            foreach ($orderItems as $item) {
                $need = BigDecimal::of($item->quantity_approved)->minus($item->quantity_dispatched);
                if ($need->isPositive() && $order->status->acceptsReservation()) {
                    $item->quantity_reserved = (string) $this->reservations->reserve($order, $item->id, $order->organization_id, $order->warehouse_id, $item->product_id, $need, (int) $actor->getAuthIdentifier());
                    $item->save();
                }
            }

            $dispatch->status = DispatchStatus::Reversed;
            $dispatch->status_reason = $reason;
            $dispatch->reversal_posting_id = $reversal->id;
            $dispatch->reversed_by = (int) $actor->getAuthIdentifier();
            $dispatch->reversed_at = now();
            $dispatch->save();

            $from = $order->status->value;
            $this->orders->refreshStatus($order->refresh());
            $this->history->record(SalesDocumentKind::Dispatch, $dispatch, 'reversed', DispatchStatus::Posted->value, $dispatch->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'dispatch_reversed', $from, $order->status->value, $dispatch->number, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('sales_dispatch.reversed', 'sales', $dispatch, ['reason' => $reason, 'reversal' => $reversal->ulid]);

            return $dispatch;
        }, attempts: 3);
    }

    private function lock(SalesDispatch $dispatch): SalesDispatch
    {
        return SalesDispatch::query()->lockForUpdate()->findOrFail($dispatch->id);
    }

    private function assertDispatchable(SalesOrder $order): void
    {
        if (! $order->status->acceptsReservation()) {
            throw new BusinessRuleViolation('Only approved orders can be dispatched.', 'ORDER_NOT_DISPATCHABLE', status: 409);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fill(SalesDispatch $dispatch, SalesOrder $order, array $data): void
    {
        $date = (string) $data['dispatch_date'];
        BusinessDates::assertNotFuture($order->organization_id, $date, 'dispatch_date');
        $dispatch->dispatch_date = Carbon::parse($date);
        $dispatch->transport_method = $data['transport_method'] ?? null;
        $dispatch->vehicle_number = $data['vehicle_number'] ?? null;
        $dispatch->driver_name = $data['driver_name'] ?? null;
        $dispatch->delivery_address = $data['delivery_address'] ?? $order->delivery_address;
        $dispatch->delivery_reference = $data['delivery_reference'] ?? null;
        $dispatch->notes = $data['notes'] ?? null;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function replaceItems(SalesDispatch $dispatch, SalesOrder $order, array $lines): void
    {
        SalesDispatchItem::query()->where('sales_dispatch_id', $dispatch->id)->delete();
        $items = SalesOrderItem::query()->where('sales_order_id', $order->id)->lockForUpdate()->get()->keyBy('ulid');
        $perItem = [];
        foreach ($lines as $index => $line) {
            $field = "lines.{$index}";
            /** @var SalesOrderItem|null $item */
            $item = $items->get((string) ($line['order_line_id'] ?? ''));
            if ($item === null) {
                throw new BusinessRuleViolation('The line does not belong to this order.', 'LINE_NOT_ON_ORDER', ["{$field}.order_line_id" => ['Unknown order line.']]);
            }
            $quantity = BigDecimal::of((string) $line['quantity']);
            if (! $quantity->isPositive()) {
                throw new BusinessRuleViolation('The quantity must be greater than zero.', 'QUANTITY_INVALID', ["{$field}.quantity" => ['Enter a quantity above zero.']]);
            }
            $perItem[$item->id] = ($perItem[$item->id] ?? BigDecimal::zero())->plus($quantity);
            $held = $this->reservations->outstandingFor($order, $item->id);
            if ($perItem[$item->id]->isGreaterThan($held)) {
                throw new BusinessRuleViolation("Only {$held} of {$item->part_number} is reserved for this order; reserve stock first.", 'EXCEEDS_RESERVED', ["{$field}.quantity" => ["Only {$held} reserved."]], 409);
            }
            $location = $this->location($dispatch, $item, $line['warehouse_location_id'] ?? null, $quantity, $field);

            $row = new SalesDispatchItem(['line_no' => $index + 1, 'quantity' => (string) $quantity->toScale(self::SCALE)]);
            $row->sales_dispatch_id = $dispatch->id;
            $row->sales_order_item_id = $item->id;
            $row->product_id = $item->product_id;
            $row->warehouse_location_id = $location;
            $row->save();
        }
    }

    /** Chosen location, or the bin that holds enough stock (largest first); null = unlocated stock. */
    private function location(SalesDispatch $dispatch, SalesOrderItem $item, ?string $ulid, BigDecimal $quantity, string $field): ?int
    {
        if ($ulid !== null && $ulid !== '') {
            $location = WarehouseLocation::query()->where('warehouse_id', $dispatch->warehouse_id)->where('ulid', $ulid)->first();
            if ($location === null) {
                throw new BusinessRuleViolation('The location does not belong to the dispatch warehouse.', 'WRONG_WAREHOUSE', ["{$field}.warehouse_location_id" => ['Unknown location.']]);
            }

            if (! $location->is_saleable) {
                throw new BusinessRuleViolation('Stock in a quarantine or damaged-goods location cannot be dispatched.', 'NON_SALEABLE_LOCATION', ["{$field}.warehouse_location_id" => ['This location is not saleable.']]);
            }

            return $location->id;
        }
        $rows = StockBalance::query()->where('warehouse_id', $dispatch->warehouse_id)->where('product_id', $item->product_id)
            ->where(fn ($q) => $q->whereNull('warehouse_location_id')->orWhereNotIn('warehouse_location_id', DB::table('warehouse_locations')->where('is_saleable', false)->select('id')))
            ->where('quantity_on_hand', '>', 0)->orderByDesc('quantity_on_hand')->get();
        $fit = $rows->first(fn (StockBalance $b) => BigDecimal::of($b->quantity_on_hand)->isGreaterThanOrEqualTo($quantity)) ?? $rows->first();

        return $fit?->warehouse_location_id;
    }

    /** @return Collection<int, SalesDispatchItem> */
    public function lines(SalesDispatch $dispatch): Collection
    {
        return SalesDispatchItem::query()->where('sales_dispatch_id', $dispatch->id)->orderBy('line_no')->get();
    }
}
