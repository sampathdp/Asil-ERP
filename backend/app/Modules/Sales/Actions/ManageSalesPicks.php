<?php

namespace App\Modules\Sales\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\ReservationService;
use App\Modules\Sales\Enums\PickStatus;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesOrderStatus;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Models\SalesPick;
use App\Modules\Sales\Models\SalesPickItem;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Picking lists. A list covers what is reserved for the order and not yet on
 * another open list; confirming records picked quantities and shortages.
 * Picking never moves stock: only a posted dispatch does.
 */
final class ManageSalesPicks
{
    private const SCALE = 4;

    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly ReservationService $reservations,
        private readonly ManageSalesOrders $orders,
        private readonly AuditLogger $audit,
    ) {}

    public function create(OrganizationMember $actor, SalesOrder $order, ?string $notes): SalesPick
    {
        $this->numbers->ensureSeries($order->organization_id, DocumentType::SalesPick);

        return DB::transaction(function () use ($actor, $order, $notes): SalesPick {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (! $order->status->acceptsReservation()) {
                throw new BusinessRuleViolation('Picking lists are made for approved orders that are not fully dispatched.', 'ORDER_NOT_PICKABLE', status: 409);
            }
            $items = SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('line_no')->lockForUpdate()->get();

            $pick = new SalesPick(['status' => PickStatus::Open, 'notes' => $notes]);
            $pick->organization_id = $order->organization_id;
            $pick->branch_id = $order->branch_id;
            $pick->number = $this->numbers->next($order->organization_id, DocumentType::SalesPick);
            $pick->sales_order_id = $order->id;
            $pick->warehouse_id = $order->warehouse_id;
            $pick->sales_representative_id = $order->sales_representative_id;
            $pick->created_by = (int) $actor->getAuthIdentifier();
            $pick->save();

            $lineNo = 0;
            foreach ($items as $item) {
                $reserved = $this->reservations->outstandingFor($order, $item->id);
                $onOpenLists = BigDecimal::of((string) SalesPickItem::query()
                    ->join('sales_picks', 'sales_picks.id', '=', 'sales_pick_items.sales_pick_id')
                    ->where('sales_pick_items.sales_order_item_id', $item->id)->where('sales_picks.status', PickStatus::Open->value)
                    ->where('sales_picks.id', '<>', $pick->id)->sum('sales_pick_items.quantity_to_pick'));
                $toPick = $reserved->minus($onOpenLists);
                if ($toPick->isLessThanOrEqualTo(0)) {
                    continue;
                }
                $row = new SalesPickItem([
                    'line_no' => ++$lineNo,
                    'part_number' => $item->part_number,
                    'description' => $item->description,
                    'unit_code' => $item->unit_code,
                    'quantity_requested' => $item->quantity_requested,
                    'quantity_reserved' => (string) $reserved,
                    'quantity_to_pick' => (string) $toPick->toScale(self::SCALE),
                ]);
                $row->sales_pick_id = $pick->id;
                $row->sales_order_item_id = $item->id;
                $row->product_id = $item->product_id;
                $row->warehouse_location_id = StockBalance::query()->where('warehouse_id', $order->warehouse_id)->where('product_id', $item->product_id)
                    ->where('quantity_on_hand', '>', 0)->orderByDesc('quantity_on_hand')->value('warehouse_location_id');
                $row->save();
            }
            if ($lineNo === 0) {
                throw new BusinessRuleViolation('Nothing is reserved and unassigned on this order. Reserve stock first.', 'NOTHING_TO_PICK', status: 409);
            }

            if (in_array($order->status, [SalesOrderStatus::Approved, SalesOrderStatus::PartiallyReserved, SalesOrderStatus::Reserved], true)) {
                $from = $order->status->value;
                $order->status = SalesOrderStatus::Picking;
                $order->save();
                $this->history->record(SalesDocumentKind::SalesOrder, $order, 'picking_started', $from, $order->status->value, $pick->number, $pick->created_by);
            }
            $this->history->record(SalesDocumentKind::Pick, $pick, 'created', null, $pick->status->value, null, $pick->created_by);
            $this->audit->record('sales_pick.created', 'sales', $pick, [], ['number' => $pick->number, 'order' => $order->number]);

            return $pick;
        }, attempts: 3);
    }

    /**
     * Confirm picked quantities. Each picked quantity is at most the quantity to pick; the rest is recorded as a shortage.
     *
     * @param  list<array{id: string, quantity_picked: string, notes?: string|null}>  $lines
     */
    public function confirm(OrganizationMember $actor, SalesPick $pick, array $lines): SalesPick
    {
        return DB::transaction(function () use ($actor, $pick, $lines): SalesPick {
            $pick = SalesPick::query()->lockForUpdate()->findOrFail($pick->id);
            $pick->status->assertCanTransitionTo(PickStatus::Completed);
            $items = SalesPickItem::query()->where('sales_pick_id', $pick->id)->orderBy('line_no')->get()->keyBy('ulid');

            $seen = [];
            foreach ($lines as $index => $line) {
                /** @var SalesPickItem|null $item */
                $item = $items->get($line['id']);
                if ($item === null) {
                    throw new BusinessRuleViolation('The line does not belong to this picking list.', 'LINE_NOT_ON_PICK', ["lines.{$index}.id" => ['Unknown line.']]);
                }
                $picked = BigDecimal::of($line['quantity_picked']);
                if ($picked->isNegative() || $picked->isGreaterThan($item->quantity_to_pick)) {
                    throw new BusinessRuleViolation("Picked quantity for {$item->part_number} must be between 0 and {$item->quantity_to_pick}.", 'PICKED_EXCEEDS_REQUIRED', ["lines.{$index}.quantity_picked" => ['Out of range.']]);
                }
                $item->quantity_picked = (string) $picked->toScale(self::SCALE);
                $item->quantity_short = (string) BigDecimal::of($item->quantity_to_pick)->minus($picked)->toScale(self::SCALE);
                $item->notes = $line['notes'] ?? null;
                $item->save();
                $seen[$item->id] = true;
            }
            if (count($seen) !== $items->count()) {
                throw new BusinessRuleViolation('Every line on the picking list must be confirmed.', 'PICK_INCOMPLETE', ['lines' => ['Confirm every line.']]);
            }

            $pick->status = PickStatus::Completed;
            $pick->picked_by = (int) $actor->getAuthIdentifier();
            $pick->picked_at = now();
            $pick->save();
            $this->history->record(SalesDocumentKind::Pick, $pick, 'confirmed', PickStatus::Open->value, $pick->status->value, null, $pick->picked_by);
            $this->audit->recordUpdate('sales_pick.confirmed', 'sales', $pick);
            $this->leavePicking($pick);

            return $pick;
        });
    }

    public function cancel(OrganizationMember $actor, SalesPick $pick, ?string $reason): SalesPick
    {
        return DB::transaction(function () use ($actor, $pick, $reason): SalesPick {
            $pick = SalesPick::query()->lockForUpdate()->findOrFail($pick->id);
            $pick->status->assertCanTransitionTo(PickStatus::Cancelled);
            $pick->status = PickStatus::Cancelled;
            $pick->save();
            $this->history->record(SalesDocumentKind::Pick, $pick, 'cancelled', PickStatus::Open->value, $pick->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('sales_pick.cancelled', 'sales', $pick, ['reason' => $reason]);
            $this->leavePicking($pick);

            return $pick;
        });
    }

    /** With no open list left the order is no longer "picking". */
    private function leavePicking(SalesPick $pick): void
    {
        $order = SalesOrder::query()->lockForUpdate()->findOrFail($pick->sales_order_id);
        if ($order->status !== SalesOrderStatus::Picking) {
            return;
        }
        $open = SalesPick::query()->where('sales_order_id', $order->id)->where('status', PickStatus::Open->value)->exists();
        if (! $open) {
            $order->status = SalesOrderStatus::Approved;
            $order->save();
            $this->orders->refreshStatus($order);
        }
    }
}
