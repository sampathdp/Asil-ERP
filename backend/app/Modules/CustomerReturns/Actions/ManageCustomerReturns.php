<?php

namespace App\Modules\CustomerReturns\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\CustomerReturns\Enums\CustomerReturnStatus;
use App\Modules\CustomerReturns\Enums\Disposition;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\CustomerReturns\Models\CustomerReturnDisposition;
use App\Modules\CustomerReturns\Models\CustomerReturnItem;
use App\Modules\CustomerReturns\Models\CustomerReturnReason;
use App\Modules\CustomerReturns\Services\ReturnReasons;
use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesInvoiceStatus;
use App\Modules\Sales\Models\SalesDispatchItem;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer returns (Stage 2.7). A return is raised against an ISSUED sales invoice.
 *
 * Quantity control: the returnable quantity of an invoice line is its invoiced quantity minus
 * what other returns hold. A return holds quantity on the invoice, dispatch and order lines
 * from creation (the requested amount), narrows to what was received, then to what was accepted,
 * and gives it all back when cancelled or rejected. Two returns can therefore never claim the same
 * units, however they race.
 *
 * Stock control: nothing here writes a stock table. Accepted goods enter stock only through
 * StockLedger::post() when the inspected return is disposed (dispose()), at the ORIGINAL
 * dispatch cost (so average cost is not distorted by today's price), into a saleable location
 * (restock) or a non-saleable one (quarantine, damaged, scrap). Scrap is then written off through
 * a draft stock adjustment that follows the normal adjustment approval.
 *
 * Lock order (shared with invoicing and dispatching): order -> return -> invoice items ->
 * dispatch items -> order items, each in ascending id.
 */
final class ManageCustomerReturns
{
    private const SCALE = 4;

    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly ReturnReasons $reasons,
        private readonly StockLedger $ledger,
        private readonly ManageStockAdjustments $adjustments,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  return_date, notes, lines[{invoice_line_id, quantity, reason_id, condition_notes?, warranty_claim?}]
     */
    public function create(OrganizationMember $actor, SalesInvoice $invoice, array $data): CustomerReturn
    {
        $this->numbers->ensureSeries($invoice->organization_id, DocumentType::CustomerReturn);
        $this->reasons->ensureDefaults($invoice->organization_id);

        return DB::transaction(function () use ($actor, $invoice, $data): CustomerReturn {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($invoice->sales_order_id);
            $invoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status !== SalesInvoiceStatus::Issued) {
                throw new BusinessRuleViolation('Goods can only be returned against an issued invoice.', 'INVOICE_NOT_ISSUED', status: 409);
            }
            $date = (string) $data['return_date'];
            BusinessDates::assertNotFuture($invoice->organization_id, $date, 'return_date');

            $return = new CustomerReturn;
            $return->organization_id = $invoice->organization_id;
            $return->branch_id = $invoice->branch_id;
            $return->number = $this->numbers->next($invoice->organization_id, DocumentType::CustomerReturn);
            $return->customer_id = $invoice->customer_id;
            $return->customer_code = $invoice->customer_code;
            $return->customer_name = $invoice->customer_name;
            $return->sales_invoice_id = $invoice->id;
            $return->sales_order_id = $order->id;
            $return->warehouse_id = $invoice->warehouse_id;
            $return->sales_representative_id = $invoice->sales_representative_id;
            $return->return_date = Carbon::parse($date);
            $return->currency_code = $invoice->currency_code;
            $return->notes = $data['notes'] ?? null;
            $return->status = CustomerReturnStatus::Draft;
            $return->created_by = (int) $actor->getAuthIdentifier();
            $return->save();

            $this->writeLines($return, $invoice, (array) $data['lines'], []);

            $this->history->record(SalesDocumentKind::CustomerReturn, $return, 'created', null, $return->status->value, null, $return->created_by);
            $this->audit->record('customer_return.created', 'customer_returns', $return, [], ['number' => $return->number, 'invoice' => $invoice->number]);

            return $return;
        }, attempts: 3);
    }

    /** @param  array<string, mixed>  $data */
    public function update(OrganizationMember $actor, CustomerReturn $return, array $data): CustomerReturn
    {
        return DB::transaction(function () use ($actor, $return, $data): CustomerReturn {
            [$return, $invoice] = $this->lockAll($return);
            if ($return->status !== CustomerReturnStatus::Draft) {
                throw new BusinessRuleViolation('Only a draft return can be edited.', 'RETURN_LOCKED', status: 409);
            }
            $date = (string) $data['return_date'];
            BusinessDates::assertNotFuture($return->organization_id, $date, 'return_date');
            $before = $this->holds($return);
            $return->return_date = Carbon::parse($date);
            $return->notes = $data['notes'] ?? null;
            $return->save();
            CustomerReturnItem::query()->where('customer_return_id', $return->id)->delete();
            $this->writeLines($return, $invoice, (array) $data['lines'], $before);
            $this->history->record(SalesDocumentKind::CustomerReturn, $return, 'updated', $return->status->value, $return->status->value, null, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('customer_return.updated', 'customer_returns', $return);

            return $return;
        }, attempts: 3);
    }

    public function submit(OrganizationMember $actor, CustomerReturn $return): CustomerReturn
    {
        return $this->move($actor, $return, CustomerReturnStatus::Submitted, 'submitted', null, function (CustomerReturn $r) use ($actor): void {
            $r->submitted_by = (int) $actor->getAuthIdentifier();
            $r->submitted_at = now();
        });
    }

    public function approve(OrganizationMember $actor, CustomerReturn $return): CustomerReturn
    {
        return $this->move($actor, $return, CustomerReturnStatus::Approved, 'approved', null, function (CustomerReturn $r) use ($actor): void {
            $id = (int) $actor->getAuthIdentifier();
            if ($r->created_by === $id || $r->submitted_by === $id) {
                throw new BusinessRuleViolation('A return must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }
            $r->approved_by = $id;
            $r->approved_at = now();
        });
    }

    public function reject(OrganizationMember $actor, CustomerReturn $return, string $reason): CustomerReturn
    {
        return $this->move($actor, $return, CustomerReturnStatus::Rejected, 'rejected', $reason);
    }

    public function returnToDraft(OrganizationMember $actor, CustomerReturn $return): CustomerReturn
    {
        return $this->move($actor, $return, CustomerReturnStatus::Draft, 'returned_to_draft', null);
    }

    public function cancel(OrganizationMember $actor, CustomerReturn $return, string $reason): CustomerReturn
    {
        return $this->move($actor, $return, CustomerReturnStatus::Cancelled, 'cancelled', $reason, function (CustomerReturn $r) use ($actor): void {
            $r->cancelled_by = (int) $actor->getAuthIdentifier();
            $r->cancelled_at = now();
        });
    }

    /**
     * Record what physically arrived. The shortfall is released straight away.
     *
     * @param  list<array{id: string, quantity_received: string}>  $lines
     */
    public function receive(OrganizationMember $actor, CustomerReturn $return, array $lines): CustomerReturn
    {
        return DB::transaction(function () use ($actor, $return, $lines): CustomerReturn {
            [$return, , $items] = $this->lockAll($return);
            $return->status->assertCanTransitionTo(CustomerReturnStatus::Received);
            $before = $this->holds($return, $items);

            $byUlid = $items->keyBy('ulid');
            $seen = [];
            foreach ($lines as $index => $line) {
                $item = $byUlid->get((string) $line['id']) ?? throw new BusinessRuleViolation('The line does not belong to this return.', 'LINE_NOT_ON_RETURN', ["lines.{$index}.id" => ['Unknown return line.']]);
                $seen[$item->id] = true;
                $received = BigDecimal::of((string) $line['quantity_received']);
                if ($received->isNegative() || $received->isGreaterThan($item->quantity_requested)) {
                    throw new BusinessRuleViolation("The received quantity of {$item->part_number} cannot exceed the {$item->quantity_requested} requested.", 'RECEIVED_EXCEEDS_REQUESTED', ["lines.{$index}.quantity_received" => ['Cannot exceed the requested quantity.']]);
                }
                $item->quantity_received = (string) $received->toScale(self::SCALE);
                $item->save();
            }
            if (count($seen) !== $items->count()) {
                throw new BusinessRuleViolation('Give the received quantity of every line (zero if it did not arrive).', 'LINES_INCOMPLETE', ['lines' => ['Every return line needs a received quantity.']]);
            }
            if ($items->every(fn (CustomerReturnItem $i) => BigDecimal::of($i->quantity_received)->isZero())) {
                throw new BusinessRuleViolation('Nothing was received. Cancel the return instead.', 'NOTHING_RECEIVED', status: 409);
            }

            $from = $return->status->value;
            $return->status = CustomerReturnStatus::Received;
            $return->received_by = (int) $actor->getAuthIdentifier();
            $return->received_at = now();
            $return->save();
            $this->applyHoldDelta($before, $this->holds($return, $items));
            $this->history->record(SalesDocumentKind::CustomerReturn, $return, 'received', $from, $return->status->value, null, $return->received_by);
            $this->audit->recordUpdate('customer_return.received', 'customer_returns', $return);

            return $return;
        }, attempts: 3);
    }

    /**
     * Inspect: per line the rejected quantity and how the accepted rest is disposed. Nothing moves yet.
     * Rejected + disposed must equal received; rejected goods never enter stock and release their quantity.
     * May be redone until the return is disposed.
     *
     * @param  list<array<string, mixed>>  $lines  {id, quantity_rejected, inspection_notes?, warranty_claim?, supplier_return_reference?, dispositions[{disposition, quantity, location_id?}]}
     */
    public function inspect(OrganizationMember $actor, CustomerReturn $return, array $lines): CustomerReturn
    {
        return DB::transaction(function () use ($actor, $return, $lines): CustomerReturn {
            [$return, , $items] = $this->lockAll($return);
            $return->status->assertCanTransitionTo(CustomerReturnStatus::Inspected);
            $before = $this->holds($return, $items);
            $byUlid = $items->keyBy('ulid');
            $locations = WarehouseLocation::query()->where('warehouse_id', $return->warehouse_id)->get()->keyBy('ulid');

            $seen = [];
            foreach ($lines as $index => $line) {
                $field = "lines.{$index}";
                /** @var CustomerReturnItem|null $item */
                $item = $byUlid->get((string) $line['id']);
                if ($item === null) {
                    throw new BusinessRuleViolation('The line does not belong to this return.', 'LINE_NOT_ON_RETURN', ["{$field}.id" => ['Unknown return line.']]);
                }
                $seen[$item->id] = true;
                $received = BigDecimal::of($item->quantity_received);
                $rejected = BigDecimal::of((string) $line['quantity_rejected']);
                $disposed = BigDecimal::zero();
                $rows = [];
                foreach ((array) ($line['dispositions'] ?? []) as $d => $row) {
                    $kind = Disposition::from((string) $row['disposition']);
                    $quantity = BigDecimal::of((string) $row['quantity']);
                    if (! $quantity->isPositive()) {
                        throw new BusinessRuleViolation('A disposition quantity must be above zero.', 'QUANTITY_INVALID', ["{$field}.dispositions.{$d}.quantity" => ['Enter a quantity above zero.']]);
                    }
                    $location = ! empty($row['location_id']) ? $locations->get((string) $row['location_id']) : null;
                    if (! empty($row['location_id']) && $location === null) {
                        throw new BusinessRuleViolation('The location does not belong to the return warehouse.', 'WRONG_WAREHOUSE', ["{$field}.dispositions.{$d}.location_id" => ['Unknown location.']]);
                    }
                    if ($location !== null && ! $location->is_active) {
                        throw new BusinessRuleViolation("Location {$location->code} is inactive.", 'MASTER_DATA_INACTIVE', ["{$field}.dispositions.{$d}.location_id" => ['The location is inactive.']]);
                    }
                    if ($kind->needsNonSaleableLocation() && ($location === null || $location->is_saleable)) {
                        throw new BusinessRuleViolation("{$kind->label()} stock needs a quarantine (not saleable) location, so it can never be sold by mistake.", 'NON_SALEABLE_LOCATION_REQUIRED', ["{$field}.dispositions.{$d}.location_id" => ['Choose a location that is not saleable.']]);
                    }
                    if (! $kind->needsNonSaleableLocation() && $location !== null && ! $location->is_saleable) {
                        throw new BusinessRuleViolation('Restocked goods cannot go into a non-saleable location.', 'SALEABLE_LOCATION_REQUIRED', ["{$field}.dispositions.{$d}.location_id" => ['Choose a saleable location.']]);
                    }
                    $disposed = $disposed->plus($quantity);
                    $rows[] = [$kind, $quantity, $location?->id];
                }
                if (! $rejected->plus($disposed)->isEqualTo($received)) {
                    throw new BusinessRuleViolation("{$item->part_number}: rejected plus disposed quantities must equal the {$received->toScale(self::SCALE)} received.", 'DISPOSITION_MISMATCH', ["{$field}.quantity_rejected" => ['Rejected plus disposed must equal the quantity received.']]);
                }
                if ($rejected->isNegative() || BigDecimal::of($item->quantity_credited)->isGreaterThan($received->minus($rejected))) {
                    throw new BusinessRuleViolation('Credit has already been raised for more than the accepted quantity.', 'ALREADY_CREDITED', ["{$field}.quantity_rejected" => ['More has been credited than this would leave accepted.']], 409);
                }

                CustomerReturnDisposition::query()->where('customer_return_item_id', $item->id)->delete();
                foreach ($rows as [$kind, $quantity, $locationId]) {
                    $row = new CustomerReturnDisposition(['disposition' => $kind, 'quantity' => (string) $quantity->toScale(self::SCALE)]);
                    $row->customer_return_item_id = $item->id;
                    $row->warehouse_location_id = $locationId;
                    $row->save();
                }
                $item->quantity_rejected = (string) $rejected->toScale(self::SCALE);
                $item->inspection_notes = $line['inspection_notes'] ?? null;
                if (array_key_exists('warranty_claim', $line)) {
                    $item->warranty_claim = (bool) $line['warranty_claim'];
                }
                // A reference to a supplier-side return only. Stage 2.5 owns supplier returns; none is created here.
                $item->supplier_return_reference = $line['supplier_return_reference'] ?? null;
                $item->save();
            }
            if (count($seen) !== $items->count()) {
                throw new BusinessRuleViolation('Inspect every line of the return.', 'LINES_INCOMPLETE', ['lines' => ['Every return line must be inspected.']]);
            }

            $from = $return->status->value;
            $return->status = CustomerReturnStatus::Inspected;
            $return->inspected_by = (int) $actor->getAuthIdentifier();
            $return->inspected_at = now();
            $return->save();
            $this->applyHoldDelta($before, $this->holds($return, $items));
            $this->history->record(SalesDocumentKind::CustomerReturn, $return, 'inspected', $from, $return->status->value, null, $return->inspected_by);
            $this->audit->recordUpdate('customer_return.inspected', 'customer_returns', $return);

            return $return;
        }, attempts: 3);
    }

    /**
     * Post the inspected dispositions to stock through the ledger, once. The return is completed in the same
     * transaction, so a posting failure leaves the return inspected and nothing moved.
     */
    public function dispose(OrganizationMember $actor, CustomerReturn $return): CustomerReturn
    {
        return DB::transaction(function () use ($actor, $return): CustomerReturn {
            [$return, , $items] = $this->lockAll($return);
            if ($return->status === CustomerReturnStatus::Completed) {
                throw new BusinessRuleViolation('This return has already been posted to stock.', 'RETURN_ALREADY_POSTED', status: 409);
            }
            $return->status->assertCanTransitionTo(CustomerReturnStatus::Completed);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($return->inspected_by === $actorId) {
                throw new BusinessRuleViolation('The goods must be posted to stock by someone other than the person who inspected them.', 'SELF_DISPOSAL', [], 403);
            }
            BusinessDates::assertNotFuture($return->organization_id, $return->return_date->toDateString(), 'return_date');

            $dispositions = CustomerReturnDisposition::query()->whereIn('customer_return_item_id', $items->pluck('id'))->orderBy('id')->get();
            $byItem = $items->keyBy('id');
            $movements = [];
            $scrap = [];
            foreach ($dispositions as $index => $row) {
                /** @var CustomerReturnItem $item */
                $item = $byItem->get($row->customer_return_item_id);
                if ($item->unit_cost === null) {
                    throw new BusinessRuleViolation("The original dispatch cost of {$item->part_number} is unknown, so the goods cannot be valued.", 'COST_BASIS_MISSING', status: 409);
                }
                $quantity = BigDecimal::of($row->quantity);
                $value = BigDecimal::of($item->unit_cost)->multipliedBy($quantity)->toScale(self::SCALE, RoundingMode::HalfUp);
                $movements[] = new MovementInstruction(
                    type: MovementType::CustomerReturn,
                    productId: $item->product_id,
                    warehouseId: $return->warehouse_id,
                    locationId: $row->warehouse_location_id,
                    quantity: $quantity,
                    totalValue: $value,
                    sourceLineUlid: $row->ulid,
                    field: "dispositions.{$index}",
                );
                if ($row->disposition === Disposition::Scrap) {
                    $scrap[$item->product_id.':'.$row->warehouse_location_id] = [
                        'product' => $item->product_id,
                        'location' => $row->warehouse_location_id,
                        'quantity' => ($scrap[$item->product_id.':'.$row->warehouse_location_id]['quantity'] ?? BigDecimal::zero())->plus($quantity),
                    ];
                }
            }

            if ($movements !== []) {
                $posting = $this->ledger->post(new PostingInstruction(
                    organizationId: $return->organization_id,
                    warehouseId: $return->warehouse_id,
                    type: PostingType::CustomerReturn,
                    source: $return,
                    referenceNumber: $return->number,
                    transactionDate: $return->return_date->toDateString(),
                    postedBy: $actorId,
                    movements: $movements,
                    notes: mb_substr("Customer return {$return->number}", 0, 500),
                ));
                $return->stock_posting_id = $posting->id;
                $byRow = StockMovement::query()->where('stock_posting_id', $posting->id)->get()->keyBy('source_line_ulid');
                foreach ($dispositions as $row) {
                    /** @var StockMovement $movement */
                    $movement = $byRow->get($row->ulid);
                    $row->stock_movement_id = $movement->id;
                    $row->unit_cost = $movement->unit_cost;
                    $row->total_value = $movement->total_value;
                    $row->save();
                }
            }

            if ($scrap !== []) {
                $warehouse = Warehouse::query()->findOrFail($return->warehouse_id);
                $adjustment = $this->adjustments->create($actor, $warehouse, $return->return_date->toDateString(), AdjustmentReason::Damaged, "Scrap from customer return {$return->number}");
                foreach ($scrap as $entry) {
                    $product = Product::query()->findOrFail($entry['product']);
                    $location = WarehouseLocation::query()->findOrFail($entry['location']);
                    $this->adjustments->addLine($adjustment, [
                        'product_id' => $product->ulid,
                        'location_id' => $location->ulid,
                        'direction' => 'decrease',
                        'quantity' => (string) $entry['quantity']->toScale(self::SCALE),
                        'notes' => "Scrap from {$return->number}",
                    ]);
                }
                $return->stock_adjustment_id = $adjustment->id;
            }

            $from = $return->status->value;
            $return->status = CustomerReturnStatus::Completed;
            $return->completed_by = $actorId;
            $return->completed_at = now();
            $return->save();
            $this->history->record(SalesDocumentKind::CustomerReturn, $return, 'posted_to_stock', $from, $return->status->value, null, $actorId);
            $this->audit->recordUpdate('customer_return.posted', 'customer_returns', $return, ['posting' => $return->stock_posting_id]);

            return $return;
        }, attempts: 3);
    }

    // --- internals ----------------------------------------------------------

    /** Shared simple transition: locks, validates, applies the hold change, records history. */
    private function move(OrganizationMember $actor, CustomerReturn $return, CustomerReturnStatus $to, string $action, ?string $reason, ?\Closure $apply = null): CustomerReturn
    {
        return DB::transaction(function () use ($actor, $return, $to, $action, $reason, $apply): CustomerReturn {
            [$return, , $items] = $this->lockAll($return);
            $return->status->assertCanTransitionTo($to);
            $before = $this->holds($return, $items);
            if ($apply !== null) {
                $apply($return);
            }
            $from = $return->status->value;
            $return->status = $to;
            $return->status_reason = $reason;
            $return->save();
            $this->applyHoldDelta($before, $this->holds($return, $items));
            $actorId = (int) $actor->getAuthIdentifier();
            $this->history->record(SalesDocumentKind::CustomerReturn, $return, $action, $from, $to->value, $reason, $actorId);
            $this->audit->recordUpdate("customer_return.{$action}", 'customer_returns', $return, $reason === null ? [] : ['reason' => $reason]);

            return $return;
        }, attempts: 3);
    }

    /**
     * Locks the order, then the return and its lines; returns [return, invoice, items].
     *
     * @return array{0: CustomerReturn, 1: SalesInvoice, 2: Collection<int, CustomerReturnItem>}
     */
    private function lockAll(CustomerReturn $return): array
    {
        $orderId = (int) CustomerReturn::query()->whereKey($return->id)->value('sales_order_id');
        SalesOrder::query()->lockForUpdate()->findOrFail($orderId);
        $return = CustomerReturn::query()->lockForUpdate()->findOrFail($return->id);
        $invoice = SalesInvoice::query()->findOrFail($return->sales_invoice_id);
        $items = CustomerReturnItem::query()->where('customer_return_id', $return->id)->orderBy('id')->lockForUpdate()->get();

        return [$return, $invoice, $items];
    }

    /**
     * Quantity this return currently holds on each invoice line.
     *
     * @param  Collection<int, CustomerReturnItem>|null  $items
     * @return array<int, BigDecimal> invoice item id => held quantity
     */
    private function holds(CustomerReturn $return, ?Collection $items = null): array
    {
        $items ??= CustomerReturnItem::query()->where('customer_return_id', $return->id)->get();
        $held = [];
        foreach ($items as $item) {
            $quantity = match ($return->status) {
                CustomerReturnStatus::Draft, CustomerReturnStatus::Submitted, CustomerReturnStatus::Approved => BigDecimal::of($item->quantity_requested),
                CustomerReturnStatus::Received => BigDecimal::of($item->quantity_received),
                CustomerReturnStatus::Inspected, CustomerReturnStatus::Completed => BigDecimal::of($item->quantity_received)->minus($item->quantity_rejected),
                CustomerReturnStatus::Rejected, CustomerReturnStatus::Cancelled => BigDecimal::zero(),
            };
            $held[$item->sales_invoice_item_id] = ($held[$item->sales_invoice_item_id] ?? BigDecimal::zero())->plus($quantity);
        }

        return $held;
    }

    /**
     * Applies the difference between two hold maps to the invoice, dispatch and order lines.
     *
     * @param  array<int, BigDecimal>  $before
     * @param  array<int, BigDecimal>  $after
     */
    private function applyHoldDelta(array $before, array $after): void
    {
        $deltas = [];
        foreach ($before + $after as $invoiceItemId => $_) {
            $delta = ($after[$invoiceItemId] ?? BigDecimal::zero())->minus($before[$invoiceItemId] ?? BigDecimal::zero());
            if (! $delta->isZero()) {
                $deltas[$invoiceItemId] = $delta;
            }
        }
        if ($deltas === []) {
            return;
        }
        ksort($deltas);
        $invoiceItems = SalesInvoiceItem::query()->whereIn('id', array_keys($deltas))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $dispatchItems = SalesDispatchItem::query()->whereIn('id', $invoiceItems->pluck('sales_dispatch_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $orderItems = SalesOrderItem::query()->whereIn('id', $invoiceItems->pluck('sales_order_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($deltas as $invoiceItemId => $delta) {
            /** @var SalesInvoiceItem $line */
            $line = $invoiceItems->get($invoiceItemId);
            $newReturned = BigDecimal::of($line->quantity_returned)->plus($delta);
            if ($newReturned->isNegative()) {
                throw new \LogicException("Returned quantity of invoice line {$line->id} would go negative.");
            }
            if ($newReturned->isGreaterThan($line->quantity)) {
                $left = BigDecimal::of($line->quantity)->minus($line->quantity_returned)->toScale(self::SCALE);
                throw new BusinessRuleViolation("Only {$left} of {$line->part_number} can still be returned against this invoice.", 'OVER_RETURN', ['lines' => ["Only {$left} of {$line->part_number} can still be returned."]], 409);
            }
            $line->quantity_returned = (string) $newReturned->toScale(self::SCALE);
            $line->save();
            foreach ([$dispatchItems->get($line->sales_dispatch_item_id), $orderItems->get($line->sales_order_item_id)] as $other) {
                /** @var SalesDispatchItem|SalesOrderItem $other */
                $other->quantity_returned = (string) BigDecimal::of($other->quantity_returned)->plus($delta)->toScale(self::SCALE);
                $other->save();
            }
        }
    }

    /**
     * Creates the lines for a draft return and holds their quantities, net of what this return already held.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<int, BigDecimal>  $already  holds before this write (an edit replaces its own lines)
     */
    private function writeLines(CustomerReturn $return, SalesInvoice $invoice, array $lines, array $already): void
    {
        $ulids = array_column($lines, 'invoice_line_id');
        $invoiceItems = SalesInvoiceItem::query()->where('sales_invoice_id', $invoice->id)->whereIn('ulid', $ulids)->orderBy('id')->get()->keyBy('ulid');
        $dispatchItems = SalesDispatchItem::query()->whereIn('id', $invoiceItems->pluck('sales_dispatch_item_id'))->get()->keyBy('id');
        $reasons = CustomerReturnReason::query()->where('organization_id', $return->organization_id)->where('is_active', true)->get()->keyBy('ulid');
        $products = Product::query()->with('unit')->whereIn('id', $invoiceItems->pluck('product_id'))->get()->keyBy('id');

        $requested = [];
        $rows = [];
        foreach ($lines as $index => $line) {
            $field = "lines.{$index}";
            /** @var SalesInvoiceItem|null $invoiceItem */
            $invoiceItem = $invoiceItems->get((string) $line['invoice_line_id']);
            if ($invoiceItem === null) {
                throw new BusinessRuleViolation('The line does not belong to this invoice.', 'LINE_NOT_ON_INVOICE', ["{$field}.invoice_line_id" => ['Unknown invoice line.']]);
            }
            $quantity = BigDecimal::of((string) $line['quantity']);
            if (! $quantity->isPositive()) {
                throw new BusinessRuleViolation('The quantity must be greater than zero.', 'QUANTITY_INVALID', ["{$field}.quantity" => ['Enter a quantity above zero.']]);
            }
            $product = $products->get($invoiceItem->product_id);
            if ($product !== null && ! $product->unit->allows_decimal && ! $quantity->getFractionalPart()->isZero()) {
                throw new BusinessRuleViolation("Quantities in {$product->unit->name} must be whole numbers.", 'QUANTITY_INVALID', ["{$field}.quantity" => ['Use a whole number.']]);
            }
            $reason = $reasons->get((string) $line['reason_id']);
            if ($reason === null) {
                throw new BusinessRuleViolation('Choose an active return reason.', 'REASON_INVALID', ["{$field}.reason_id" => ['Unknown or inactive reason.']]);
            }
            $requested[$invoiceItem->id] = ($requested[$invoiceItem->id] ?? BigDecimal::zero())->plus($quantity);
            $rows[] = [$invoiceItem, $quantity, $reason, $line];
        }

        // Hold the net change first: it locks the lines and refuses an over-return before any row is written.
        $this->applyHoldDelta($already, $requested);

        foreach ($rows as $index => [$invoiceItem, $quantity, $reason, $line]) {
            $dispatchItem = $dispatchItems->get($invoiceItem->sales_dispatch_item_id);
            $item = new CustomerReturnItem([
                'line_no' => $index + 1,
                'part_number' => $invoiceItem->part_number,
                'description' => $invoiceItem->description,
                'unit_code' => $invoiceItem->unit_code,
                'quantity_requested' => (string) $quantity->toScale(self::SCALE),
                'unit_price' => $invoiceItem->unit_price,
                // The cost the goods LEFT stock at: restocking uses it, not today's average.
                'unit_cost' => $dispatchItem?->unit_cost,
                'condition_notes' => $line['condition_notes'] ?? null,
                'warranty_claim' => (bool) ($line['warranty_claim'] ?? false),
            ]);
            $item->customer_return_id = $return->id;
            $item->sales_invoice_item_id = $invoiceItem->id;
            $item->sales_dispatch_item_id = $invoiceItem->sales_dispatch_item_id;
            $item->sales_order_item_id = $invoiceItem->sales_order_item_id;
            $item->product_id = $invoiceItem->product_id;
            $item->reason_id = $reason->id;
            $item->save();
        }
    }
}
