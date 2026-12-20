<?php

namespace App\Modules\Sales\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\ReservationService;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesOrderStatus;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Models\SalesOrderRevision;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\Models\SalesQuotationItem;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Sales\Services\SalesCreditCheck;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesLinePricer;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales orders. Prices come from the price lists at creation and are copied
 * onto the lines (never re-read). Totals are computed here, never trusted from
 * the client. Reserving earmarks stock only (ReservationService); stock moves
 * only when a dispatch is posted.
 *
 * Lock order: order -> customer -> order items -> (ReservationService: product -> reservation).
 */
final class ManageSalesOrders
{
    private const SCALE = 4;

    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly SalesCreditCheck $credit,
        private readonly ReservationService $reservations,
        private readonly SalesLinePricer $pricer,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated payload (see SaveSalesOrderRequest)
     */
    public function create(OrganizationMember $actor, Customer $customer, Warehouse $warehouse, array $data): SalesOrder
    {
        $this->numbers->ensureSeries($actor->organizationId(), DocumentType::SalesOrder);

        return DB::transaction(function () use ($actor, $customer, $warehouse, $data): SalesOrder {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $this->assertCustomerServable($actor, $customer);

            $order = new SalesOrder;
            $order->organization_id = $actor->organizationId();
            $order->number = $this->numbers->next($order->organization_id, DocumentType::SalesOrder);
            $order->status = SalesOrderStatus::Draft;
            $order->created_by = (int) $actor->getAuthIdentifier();
            $this->fillHeader($order, $customer, $warehouse, $data);
            $order->save();
            $this->replaceItems($actor, $order, (array) $data['lines']);

            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'created', null, $order->status->value, null, $order->created_by);
            $this->audit->record('sales_order.created', 'sales', $order, [], $this->snapshot($order));

            return $order;
        }, attempts: 3);
    }

    /**
     * Draft order from an accepted quotation: header and every price snapshot are
     * copied exactly (no re-pricing). Runs inside the caller's transaction; the
     * numbering series must already exist (ensureSeries before the transaction).
     */
    public function createFromQuotation(OrganizationMember $actor, SalesQuotation $quotation): SalesOrder
    {
        $customer = Customer::query()->lockForUpdate()->findOrFail($quotation->customer_id);
        $this->assertCustomerServable($actor, $customer);

        $order = new SalesOrder;
        $order->organization_id = $quotation->organization_id;
        $order->number = $this->numbers->next($order->organization_id, DocumentType::SalesOrder);
        $order->status = SalesOrderStatus::Draft;
        $order->created_by = (int) $actor->getAuthIdentifier();
        $order->branch_id = $quotation->branch_id;
        $order->customer_id = $customer->id;
        $order->customer_code = $quotation->customer_code;
        $order->customer_name = $quotation->customer_name;
        $order->delivery_address = $quotation->delivery_address;
        $order->sales_representative_id = $quotation->sales_representative_id;
        $order->sales_channel = $quotation->sales_channel;
        $order->payment_terms = $quotation->payment_terms;
        $order->warehouse_id = $quotation->warehouse_id;
        $order->order_date = Carbon::parse(BusinessDates::today($order->organization_id));
        $order->currency_code = $quotation->currency_code;
        $order->notes = $quotation->notes;
        $order->quotation_id = $quotation->id;
        $order->save();

        foreach (SalesQuotationItem::query()->where('sales_quotation_id', $quotation->id)->orderBy('line_no')->get() as $line) {
            $item = new SalesOrderItem([
                'line_no' => $line->line_no,
                'part_number' => $line->part_number,
                'description' => $line->description,
                'unit_code' => $line->unit_code,
                'price_type' => $line->price_type,
                'list_price' => $line->list_price,
                'unit_price' => $line->unit_price,
                'override_reason' => $line->override_reason,
                'tax_snapshot' => $line->tax_snapshot,
                'quantity_requested' => $line->quantity_requested,
                'quantity_approved' => '0.0000',
                'line_total' => $line->line_total,
            ]);
            $item->sales_order_id = $order->id;
            $item->product_id = $line->product_id;
            $item->unit_of_measure_id = $line->unit_of_measure_id;
            $item->override_by = $line->override_by;
            $item->save();
        }
        $this->recalculate($order);
        $this->history->record(SalesDocumentKind::SalesOrder, $order, 'created', null, $order->status->value, "From quotation {$quotation->number}", $order->created_by);
        $this->audit->record('sales_order.created', 'sales', $order, [], $this->snapshot($order), ['quotation' => $quotation->number], $order->created_by);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, SalesOrder $order, Customer $customer, Warehouse $warehouse, array $data): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order, $customer, $warehouse, $data): SalesOrder {
            $order = $this->lock($order);
            if (! $order->status->isEditable()) {
                throw new BusinessRuleViolation('Only draft orders can be edited. Use a revision for approved orders.', 'ORDER_LOCKED', status: 409);
            }
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $this->assertCustomerServable($actor, $customer);
            $before = $this->snapshot($order);
            $this->fillHeader($order, $customer, $warehouse, $data);
            $order->save();
            $this->replaceItems($actor, $order, (array) $data['lines']);
            $order->refresh();
            $this->audit->record('sales_order.updated', 'sales', $order, $before, $this->snapshot($order), [], (int) $actor->getAuthIdentifier());

            return $order;
        });
    }

    public function submit(OrganizationMember $actor, SalesOrder $order, ?string $creditOverrideReason): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order, $creditOverrideReason): SalesOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo(SalesOrderStatus::Submitted);
            $items = $this->items($order);
            if ($items->filter(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_requested)->isPositive())->isEmpty()) {
                throw new BusinessRuleViolation('An order needs at least one line with a quantity.', 'ORDER_EMPTY');
            }
            $this->applyCredit($actor, $order, $creditOverrideReason, BigDecimal::of($order->total));

            $order->status = SalesOrderStatus::Submitted;
            $order->submitted_by = (int) $actor->getAuthIdentifier();
            $order->submitted_at = now();
            $order->save();
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'submitted', SalesOrderStatus::Draft->value, $order->status->value, null, $order->submitted_by);
            $this->audit->recordUpdate('sales_order.submitted', 'sales', $order, ['credit_check' => $order->credit_check]);

            return $order;
        });
    }

    public function approve(OrganizationMember $actor, SalesOrder $order): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order): SalesOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo(SalesOrderStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($order->created_by === $actorId || $order->submitted_by === $actorId) {
                throw new BusinessRuleViolation('An order must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }
            // Re-check credit under the customer lock; a recorded override stands.
            if ($order->credit_check !== 'override') {
                $this->applyCredit($actor, $order, null, BigDecimal::of($order->total));
            }
            foreach ($this->items($order) as $item) {
                $item->quantity_approved = $item->quantity_requested;
                $item->save();
            }

            $order->status = SalesOrderStatus::Approved;
            $order->approved_by = $actorId;
            $order->approved_at = now();
            $order->save();
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'approved', SalesOrderStatus::Submitted->value, $order->status->value, null, $actorId);
            $this->audit->recordUpdate('sales_order.approved', 'sales', $order);

            return $order;
        });
    }

    public function reject(OrganizationMember $actor, SalesOrder $order, string $reason): SalesOrder
    {
        return $this->close($actor, $order, SalesOrderStatus::Rejected, 'rejected', $reason);
    }

    /** Cancel before any dispatch; releases every reservation. */
    public function cancel(OrganizationMember $actor, SalesOrder $order, ?string $reason): SalesOrder
    {
        return $this->close($actor, $order, SalesOrderStatus::Cancelled, 'cancelled', $reason);
    }

    /** Return a submitted order to draft for the maker to correct. */
    public function returnToDraft(OrganizationMember $actor, SalesOrder $order, string $reason): SalesOrder
    {
        return $this->close($actor, $order, SalesOrderStatus::Draft, 'returned_to_draft', $reason);
    }

    /**
     * Reserve stock for the approved quantities (all lines, or the given line ids).
     * Partial when stock is short; never over-reserves.
     *
     * @param  list<string>|null  $lineUlids
     */
    public function reserve(OrganizationMember $actor, SalesOrder $order, ?array $lineUlids = null): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order, $lineUlids): SalesOrder {
            $order = $this->lock($order);
            if (! $order->status->acceptsReservation()) {
                throw new BusinessRuleViolation('Stock can only be reserved for approved orders that are not fully dispatched.', 'ORDER_NOT_RESERVABLE', status: 409);
            }
            $from = $order->status->value;
            $warehouse = Warehouse::query()->findOrFail($order->warehouse_id);
            if (! $warehouse->is_active) {
                throw new BusinessRuleViolation('The order warehouse is inactive.', 'MASTER_DATA_INACTIVE');
            }
            $reserved = BigDecimal::zero();
            foreach ($this->items($order) as $item) {
                if ($lineUlids !== null && ! in_array($item->ulid, $lineUlids, true)) {
                    continue;
                }
                $needed = BigDecimal::of($item->quantity_approved)->minus($item->quantity_dispatched);
                if ($needed->isLessThanOrEqualTo(0)) {
                    continue;
                }
                $now = $this->reservations->reserve($order, $item->id, $order->organization_id, $order->warehouse_id, $item->product_id, $needed, (int) $actor->getAuthIdentifier());
                $reserved = $reserved->plus($now->minus($item->quantity_reserved));
                $item->quantity_reserved = (string) $now;
                $item->save();
            }
            $this->refreshStatus($order);
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'reserved', $from, $order->status->value, null, (int) $actor->getAuthIdentifier());
            $this->audit->record('sales_order.reserved', 'sales', $order, [], ['status' => $order->status->value], ['newly_reserved' => (string) $reserved->toScale(self::SCALE)], (int) $actor->getAuthIdentifier());

            return $order;
        }, attempts: 3);
    }

    /**
     * Release reservations of the order (all lines, or one line; all outstanding or a quantity).
     */
    public function release(OrganizationMember $actor, SalesOrder $order, string $reason, ?string $lineUlid = null, ?string $quantity = null): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order, $reason, $lineUlid, $quantity): SalesOrder {
            $order = $this->lock($order);
            if (! $order->status->acceptsReservation()) {
                throw new BusinessRuleViolation('Reservations can only be released while the order is open.', 'ORDER_NOT_RESERVABLE', status: 409);
            }
            $from = $order->status->value;
            foreach ($this->items($order) as $item) {
                if ($lineUlid !== null && $item->ulid !== $lineUlid) {
                    continue;
                }
                $this->reservations->release($order, $item->id, $quantity === null ? null : BigDecimal::of($quantity), $reason, (int) $actor->getAuthIdentifier());
                $item->quantity_reserved = (string) $this->reservations->outstandingFor($order, $item->id);
                $item->save();
            }
            $this->refreshStatus($order);
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'released', $from, $order->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->record('sales_order.reservation_released', 'sales', $order, [], ['status' => $order->status->value], ['reason' => $reason], (int) $actor->getAuthIdentifier());

            return $order;
        });
    }

    /**
     * Revise an approved order: change quantities (never below dispatched or
     * invoiced) or add lines. Reservations above the new need are released.
     *
     * @param  list<array<string, mixed>>  $lines  existing lines carry "id"; new lines carry "product_id"
     */
    public function revise(OrganizationMember $actor, SalesOrder $order, array $lines, string $reason, ?string $creditOverrideReason = null): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order, $lines, $reason, $creditOverrideReason): SalesOrder {
            $order = $this->lock($order);
            if (! $order->status->isRevisable()) {
                throw new BusinessRuleViolation('Only approved orders in fulfilment can be revised.', 'ORDER_NOT_REVISABLE', status: 409);
            }
            $before = $this->snapshot($order);
            $items = $this->items($order)->keyBy('ulid');
            $oldTotal = BigDecimal::of($order->total);
            $nextLine = $items->count();

            foreach ($lines as $index => $line) {
                $field = "lines.{$index}";
                if (! empty($line['id'])) {
                    /** @var SalesOrderItem|null $item */
                    $item = $items->get($line['id']);
                    if ($item === null) {
                        throw new BusinessRuleViolation('A revised line does not belong to this order.', 'LINE_NOT_ON_ORDER', ["{$field}.id" => ['Unknown line.']]);
                    }
                    $quantity = $this->quantity((string) $line['quantity'], $item->product_id, "{$field}.quantity", allowZero: true);
                    $floor = BigDecimal::of($item->quantity_dispatched);
                    if (BigDecimal::of($item->quantity_invoiced)->isGreaterThan($floor)) {
                        $floor = BigDecimal::of($item->quantity_invoiced);
                    }
                    if ($quantity->isLessThan($floor)) {
                        throw new BusinessRuleViolation("Cannot reduce {$item->part_number} below the quantity already dispatched or invoiced ({$floor->toScale(self::SCALE)}).", 'BELOW_DISPATCHED', ["{$field}.quantity" => ['Below dispatched quantity.']], 409);
                    }
                    $item->quantity_requested = (string) $quantity->toScale(self::SCALE);
                    $item->quantity_approved = (string) $quantity->toScale(self::SCALE);
                    $item->line_total = (string) $this->lineTotal($quantity, BigDecimal::of($item->unit_price));
                    $item->save();
                } else {
                    $this->addItem($actor, $order, $line, $field, ++$nextLine, approved: true);
                }
            }

            $order->refresh();
            $this->recalculate($order);
            $newTotal = BigDecimal::of($order->total);
            if ($newTotal->isGreaterThan($oldTotal)) {
                $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
                $extra = Amounts::parse((string) $newTotal->minus($oldTotal)->toScale(self::SCALE), $order->currency_code);
                $order->credit_check = $this->credit->evaluate($order, $customer, $creditOverrideReason, $actor->can(P::ORDERS_OVERRIDE_CREDIT), $extra);
                $this->recordOverride($actor, $order, $creditOverrideReason);
            }

            // Release reservations that exceed the new need.
            foreach ($this->items($order) as $item) {
                $need = BigDecimal::of($item->quantity_approved)->minus($item->quantity_dispatched);
                $held = $this->reservations->outstandingFor($order, $item->id);
                if ($held->isGreaterThan($need)) {
                    $this->reservations->release($order, $item->id, $held->minus($need), "Order revision: {$reason}", (int) $actor->getAuthIdentifier());
                }
                $item->quantity_reserved = (string) $this->reservations->outstandingFor($order, $item->id);
                $item->save();
            }

            $order->revision_no++;
            $order->save();
            $revision = new SalesOrderRevision([
                'revision_no' => $order->revision_no,
                'reason' => $reason,
                'before_snapshot' => $before,
                'after_snapshot' => $this->snapshot($order->refresh()),
            ]);
            $revision->sales_order_id = $order->id;
            $revision->revised_by = (int) $actor->getAuthIdentifier();
            $revision->save();

            $from = $order->status->value;
            $this->refreshStatus($order);
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'revised', $from, $order->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->record('sales_order.revised', 'sales', $order, $before, $this->snapshot($order), ['reason' => $reason, 'revision_no' => $order->revision_no], (int) $actor->getAuthIdentifier());

            return $order;
        }, attempts: 3);
    }

    /**
     * Derive the header status from line progress. Public so dispatch and
     * invoice actions (same module) reuse it inside their own transactions.
     */
    public function refreshStatus(SalesOrder $order): void
    {
        if (! $order->status->isRevisable()) {
            return;
        }
        $items = $this->items($order)->filter(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_approved)->isPositive());
        $allDispatched = $items->every(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_dispatched)->isEqualTo($i->quantity_approved));
        $anyDispatched = $items->contains(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_dispatched)->isPositive());
        $allInvoiced = $items->every(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_invoiced)->isEqualTo($i->quantity_approved));
        $anyInvoiced = $items->contains(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_invoiced)->isPositive());

        $target = match (true) {
            $items->isNotEmpty() && $allInvoiced => SalesOrderStatus::Invoiced,
            $anyInvoiced => SalesOrderStatus::PartiallyInvoiced,
            $items->isNotEmpty() && $allDispatched => SalesOrderStatus::Dispatched,
            $anyDispatched => SalesOrderStatus::PartiallyDispatched,
            $order->status === SalesOrderStatus::Picking => SalesOrderStatus::Picking,
            $this->fullyReserved($items) => SalesOrderStatus::Reserved,
            $items->contains(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_reserved)->isPositive()) => SalesOrderStatus::PartiallyReserved,
            default => SalesOrderStatus::Approved,
        };
        if ($target !== $order->status) {
            $order->status = $target;
            $order->save();
        }
    }

    /** @param  \Illuminate\Support\Collection<int, SalesOrderItem>  $items */
    private function fullyReserved($items): bool
    {
        return $items->isNotEmpty() && $items->every(function (SalesOrderItem $i): bool {
            $need = BigDecimal::of($i->quantity_approved)->minus($i->quantity_dispatched);

            return $need->isLessThanOrEqualTo(0) || BigDecimal::of($i->quantity_reserved)->isGreaterThanOrEqualTo($need);
        });
    }

    private function close(OrganizationMember $actor, SalesOrder $order, SalesOrderStatus $to, string $action, ?string $reason): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order, $to, $action, $reason): SalesOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo($to);
            $from = $order->status->value;
            $actorId = (int) $actor->getAuthIdentifier();

            if ($to === SalesOrderStatus::Cancelled) {
                $items = $this->items($order);
                if ($items->contains(fn (SalesOrderItem $i) => BigDecimal::of($i->quantity_dispatched)->isPositive())) {
                    throw new BusinessRuleViolation('Dispatched goods cannot be cancelled. Reverse the dispatch first.', 'ORDER_HAS_DISPATCHES', status: 409);
                }
                foreach ($items as $item) {
                    $this->reservations->release($order, $item->id, null, $reason ?? 'Order cancelled', $actorId);
                    $item->quantity_reserved = '0.0000';
                    $item->save();
                }
                $order->cancelled_by = $actorId;
                $order->cancelled_at = now();
            }
            $order->status = $to;
            $order->status_reason = $reason;
            $order->save();
            $this->history->record(SalesDocumentKind::SalesOrder, $order, $action, $from, $to->value, $reason, $actorId);
            $this->audit->recordUpdate("sales_order.{$action}", 'sales', $order, ['reason' => $reason]);

            return $order;
        });
    }

    private function lock(SalesOrder $order): SalesOrder
    {
        return SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
    }

    /** @return Collection<int, SalesOrderItem> */
    private function items(SalesOrder $order): Collection
    {
        return SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('line_no')->lockForUpdate()->get();
    }

    private function assertCustomerServable(OrganizationMember $actor, Customer $customer): void
    {
        if (! SalesScope::customers($actor, Customer::query())->whereKey($customer->id)->exists()) {
            throw new BusinessRuleViolation('This customer is not assigned to you.', 'CUSTOMER_OUT_OF_SCOPE', status: 403);
        }
        if ($customer->status !== ApprovalStatus::Active) {
            throw new BusinessRuleViolation('Orders can only be placed for approved, active customers.', 'CUSTOMER_NOT_ACTIVE');
        }
    }

    /** @param  array<string, mixed>  $data */
    private function fillHeader(SalesOrder $order, Customer $customer, Warehouse $warehouse, array $data): void
    {
        $base = (string) Organization::query()->whereKey($order->organization_id)->value('base_currency');
        if ($customer->currency_code !== $base) {
            throw new BusinessRuleViolation("The customer's currency ({$customer->currency_code}) differs from the organisation currency ({$base}); foreign-currency sales are not supported.", 'FX_NOT_SUPPORTED');
        }
        if (! $warehouse->is_active) {
            throw new BusinessRuleViolation('The selected warehouse is inactive.', 'MASTER_DATA_INACTIVE', ['warehouse_id' => ['The warehouse is inactive.']]);
        }
        $channel = SalesChannel::from((string) $data['sales_channel']);
        $terms = PaymentTerms::from((string) $data['payment_terms']);
        if ($channel === SalesChannel::Retail && $terms === PaymentTerms::Credit) {
            throw new BusinessRuleViolation('Retail orders are cash orders.', 'RETAIL_CASH_ONLY', ['payment_terms' => ['Retail orders must be paid in cash.']]);
        }
        $orderDate = (string) $data['order_date'];
        BusinessDates::assertNotFuture($order->organization_id, $orderDate, 'order_date');

        $order->branch_id = $warehouse->branch_id;
        $order->customer_id = $customer->id;
        $order->customer_code = $customer->code;
        $order->customer_name = $customer->shop_name;
        $order->delivery_address = $data['delivery_address'] ?? trim(implode(', ', array_filter([$customer->address_line1, $customer->address_line2, $customer->city])));
        // Snapshot of the representative responsible today; later reassignment does not touch it.
        $order->sales_representative_id = $customer->sales_representative_id;
        $order->sales_channel = $channel;
        $order->payment_terms = $terms;
        $order->warehouse_id = $warehouse->id;
        $order->order_date = Carbon::parse($orderDate);
        $order->required_date = $data['required_date'] ?? null;
        $order->customer_reference = $data['customer_reference'] ?? null;
        $order->notes = $data['notes'] ?? null;
        $order->currency_code = $base;
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function replaceItems(OrganizationMember $actor, SalesOrder $order, array $lines): void
    {
        SalesOrderItem::query()->where('sales_order_id', $order->id)->delete();
        foreach ($lines as $index => $line) {
            $this->addItem($actor, $order, $line, "lines.{$index}", $index + 1);
        }
        $this->recalculate($order);
    }

    /** @param  array<string, mixed>  $line */
    private function addItem(OrganizationMember $actor, SalesOrder $order, array $line, string $field, int $lineNo, bool $approved = false): SalesOrderItem
    {
        $priced = $this->pricer->price($actor, $order->organization_id, $order->sales_channel, $order->payment_terms, $order->order_date, $line, $field);

        $item = new SalesOrderItem($priced['attributes'] + ['line_no' => $lineNo]);
        $item->quantity_approved = $approved ? (string) $priced['quantity']->toScale(self::SCALE) : '0.0000';
        $item->sales_order_id = $order->id;
        $item->product_id = $priced['product']->id;
        $item->unit_of_measure_id = $priced['product']->unit_of_measure_id;
        $item->override_by = $priced['override_by'];
        $item->save();

        return $item;
    }

    private function quantity(string $value, int $productId, string $field, ?Product $product = null, bool $allowZero = false): BigDecimal
    {
        return $this->pricer->quantity($value, $product ?? Product::query()->with('unit')->findOrFail($productId), $field, $allowZero);
    }

    private function lineTotal(BigDecimal $quantity, BigDecimal|string $unitPrice): BigDecimal
    {
        return SalesLinePricer::lineTotal($quantity, $unitPrice);
    }

    private function recalculate(SalesOrder $order): void
    {
        $subtotal = BigDecimal::zero();
        foreach (SalesOrderItem::query()->where('sales_order_id', $order->id)->get() as $item) {
            $subtotal = $subtotal->plus($item->line_total);
        }
        $order->subtotal = (string) $subtotal->toScale(self::SCALE);
        // No tax is configured or invented; the column stays zero until tax rules are approved.
        $order->tax_total = '0.0000';
        $order->total = (string) $subtotal->toScale(self::SCALE);
        $order->save();
    }

    private function applyCredit(OrganizationMember $actor, SalesOrder $order, ?string $overrideReason, BigDecimal $amount): void
    {
        $customer = Customer::query()->lockForUpdate()->findOrFail($order->customer_id);
        $order->credit_check = $this->credit->evaluate(
            $order,
            $customer,
            $overrideReason,
            $actor->can(P::ORDERS_OVERRIDE_CREDIT),
            Amounts::parse((string) $amount->toScale(self::SCALE), $order->currency_code),
        );
        $this->recordOverride($actor, $order, $overrideReason);
    }

    private function recordOverride(OrganizationMember $actor, SalesOrder $order, ?string $reason): void
    {
        if ($order->credit_check === 'override') {
            $order->credit_override_reason = $reason;
            $order->credit_override_by = (int) $actor->getAuthIdentifier();
            $this->audit->record('sales_order.credit_overridden', 'sales', $order, [], ['reason' => $reason], [], (int) $actor->getAuthIdentifier());
        }
        $order->save();
    }

    /** @return array<string, mixed> */
    private function snapshot(SalesOrder $order): array
    {
        return [
            'number' => $order->number,
            'customer_id' => $order->customer_id,
            'warehouse_id' => $order->warehouse_id,
            'sales_channel' => $order->sales_channel->value,
            'payment_terms' => $order->payment_terms->value,
            'total' => $order->total,
            'revision_no' => $order->revision_no,
            'lines' => SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('line_no')->get()->map(fn (SalesOrderItem $i): array => [
                'product' => $i->product_id,
                'requested' => $i->quantity_requested,
                'approved' => $i->quantity_approved,
                'unit_price' => $i->unit_price,
                'list_price' => $i->list_price,
            ])->all(),
        ];
    }
}
