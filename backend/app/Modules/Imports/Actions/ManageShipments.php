<?php

namespace App\Modules\Imports\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Imports\Enums\CostStatus;
use App\Modules\Imports\Enums\RateType;
use App\Modules\Imports\Enums\ShipmentStatus;
use App\Modules\Imports\Enums\ShipmentType;
use App\Modules\Imports\Models\ImportExchangeRate;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Imports\Models\ImportShipmentGrnLink;
use App\Modules\Imports\Models\ImportShipmentInvoice;
use App\Modules\Imports\Models\ImportShipmentItem;
use App\Modules\Imports\Models\ImportShipmentOrder;
use App\Modules\Imports\Services\ShipmentHistory;
use App\Modules\Imports\Services\ShipmentReceiving;
use App\Modules\Organization\Models\Organization;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\Purchasing\Support\PurchaseAmounts;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Services\SupplierDirectory;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Import shipments: header, lifecycle, links to Purchasing documents and the
 * product lines. A shipment never creates stock. Goods enter inventory only
 * through the Purchasing goods receipt workflow; the shipment links to the
 * receipts and derives what has arrived from the posted ones.
 *
 * Lock order: shipment -> purchase order -> purchase order lines (ascending).
 */
final class ManageShipments
{
    private const HEADER_FIELDS = [
        'name', 'shipment_type', 'shipping_method', 'origin_country', 'origin_port', 'destination_country', 'destination_port',
        'booking_date', 'dispatch_date', 'estimated_arrival_date', 'freight_forwarder', 'shipping_agent', 'tracking_reference',
        'bill_of_lading_number', 'airway_bill_number', 'container_number', 'notes', 'internal_remarks',
    ];

    /** Details that may still change after approval (tracking, not commercial structure). */
    private const TRACKING_FIELDS = [
        'shipping_method', 'dispatch_date', 'estimated_arrival_date', 'freight_forwarder', 'shipping_agent', 'tracking_reference',
        'bill_of_lading_number', 'airway_bill_number', 'container_number', 'notes', 'internal_remarks', 'booking_date',
    ];

    public function __construct(
        private readonly PurchasingNumbers $numbers,
        private readonly ShipmentHistory $history,
        private readonly ShipmentReceiving $receiving,
        private readonly ManageExchangeRates $rates,
        private readonly SupplierDirectory $suppliers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, Supplier $supplier, Warehouse $warehouse, array $data): ImportShipment
    {
        $this->suppliers->usable($supplier);
        $this->numbers->ensureSeries($actor->organizationId(), DocumentType::ImportShipment);

        return DB::transaction(function () use ($actor, $supplier, $warehouse, $data): ImportShipment {
            $shipment = new ImportShipment;
            $shipment->organization_id = $actor->organizationId();
            $shipment->branch_id = $warehouse->branch_id;
            $shipment->number = $this->numbers->next($actor->organizationId(), DocumentType::ImportShipment);
            $shipment->supplier_id = $supplier->id;
            $shipment->destination_warehouse_id = $warehouse->id;
            $shipment->status = ShipmentStatus::Draft;
            $shipment->created_by = (int) $actor->getAuthIdentifier();
            $this->fill($shipment, $data, self::HEADER_FIELDS);
            $this->assertDates($shipment);
            $shipment->save();

            $this->history->record($shipment, 'created', null, $shipment->status->value, null, $shipment->created_by);
            $this->audit->record('import_shipment.created', 'imports', $shipment, [], $this->snapshot($shipment));

            return $shipment;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, ImportShipment $shipment, ?Warehouse $warehouse, array $data): ImportShipment
    {
        return DB::transaction(function () use ($actor, $shipment, $warehouse, $data): ImportShipment {
            $shipment = $this->lock($shipment);
            if (! $shipment->status->isOpen()) {
                throw new BusinessRuleViolation('A closed or cancelled shipment cannot be changed.', 'SHIPMENT_LOCKED', status: 409);
            }
            $before = $this->snapshot($shipment);

            if ($shipment->status->isEditable()) {
                $this->fill($shipment, $data, self::HEADER_FIELDS);
                if ($warehouse !== null) {
                    $shipment->destination_warehouse_id = $warehouse->id;
                    $shipment->branch_id = $warehouse->branch_id;
                }
            } else {
                $this->fill($shipment, $data, self::TRACKING_FIELDS);
            }
            $this->assertDates($shipment);
            $shipment->save();

            $this->audit->record('import_shipment.updated', 'imports', $shipment, $before, $this->snapshot($shipment), [], (int) $actor->getAuthIdentifier());

            return $shipment;
        });
    }

    public function submit(OrganizationMember $actor, ImportShipment $shipment): ImportShipment
    {
        return DB::transaction(function () use ($actor, $shipment): ImportShipment {
            $shipment = $this->lock($shipment);
            $shipment->status->assertCanTransitionTo(ShipmentStatus::PendingApproval);
            if (! $shipment->orderLinks()->exists() || ! $shipment->items()->exists()) {
                throw new BusinessRuleViolation('Link at least one purchase order and add at least one item before submitting.', 'SHIPMENT_INCOMPLETE');
            }

            $shipment->status = ShipmentStatus::PendingApproval;
            $shipment->submitted_by = (int) $actor->getAuthIdentifier();
            $shipment->save();
            $this->history->record($shipment, 'submitted', ShipmentStatus::Draft->value, $shipment->status->value, null, $shipment->submitted_by);
            $this->audit->recordUpdate('import_shipment.submitted', 'imports', $shipment);

            return $shipment;
        });
    }

    public function approve(OrganizationMember $actor, ImportShipment $shipment): ImportShipment
    {
        return DB::transaction(function () use ($actor, $shipment): ImportShipment {
            $shipment = $this->lock($shipment);
            $shipment->status->assertCanTransitionTo(ShipmentStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($shipment->created_by === $actorId || $shipment->submitted_by === $actorId) {
                throw new BusinessRuleViolation('A shipment must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }

            $shipment->status = ShipmentStatus::Approved;
            $shipment->approved_by = $actorId;
            $shipment->approved_at = now();
            $shipment->save();
            $this->history->record($shipment, 'approved', ShipmentStatus::PendingApproval->value, $shipment->status->value, null, $actorId);
            $this->audit->recordUpdate('import_shipment.approved', 'imports', $shipment);

            return $shipment;
        });
    }

    public function reject(OrganizationMember $actor, ImportShipment $shipment, string $reason): ImportShipment
    {
        return DB::transaction(function () use ($actor, $shipment, $reason): ImportShipment {
            $shipment = $this->lock($shipment);
            $shipment->status->assertCanTransitionTo(ShipmentStatus::Draft);
            $shipment->status = ShipmentStatus::Draft;
            $shipment->status_reason = $reason;
            $shipment->submitted_by = null;
            $shipment->save();
            $this->history->record($shipment, 'rejected', ShipmentStatus::PendingApproval->value, $shipment->status->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('import_shipment.rejected', 'imports', $shipment, ['reason' => $reason]);

            return $shipment;
        });
    }

    /**
     * A controlled move to a later step (booked ... closed, or cancelled).
     * Never accepts a status the lifecycle does not allow from the current one.
     *
     * @param  array{status: string, reason?: string|null, date?: string|null}  $data
     */
    public function transition(OrganizationMember $actor, ImportShipment $shipment, array $data): ImportShipment
    {
        $target = ShipmentStatus::tryFrom((string) $data['status'])
            ?? throw ValidationException::withMessages(['status' => 'Unknown status.']);
        if (! $target->isManualTarget()) {
            throw new BusinessRuleViolation('Submission and approval have their own actions.', 'USE_APPROVAL_WORKFLOW');
        }
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
        if ($target->reasonRequired() && ($reason === null || mb_strlen($reason) < 3)) {
            throw ValidationException::withMessages(['reason' => 'A reason is required for this step.']);
        }

        return DB::transaction(function () use ($actor, $shipment, $target, $reason, $data): ImportShipment {
            $shipment = $this->lock($shipment);
            $from = $shipment->status;
            $from->assertCanTransitionTo($target);
            $date = isset($data['date']) && $data['date'] !== '' ? (string) $data['date'] : null;

            match ($target) {
                ShipmentStatus::Arrived => $shipment->actual_arrival_date = Carbon::parse($date ?? now()->toDateString()),
                ShipmentStatus::CustomsCleared => $shipment->customs_clearance_date = Carbon::parse($date ?? now()->toDateString()),
                ShipmentStatus::Cancelled => $this->assertCancellable($shipment),
                ShipmentStatus::PartiallyReceived, ShipmentStatus::FullyReceived => $this->assertReceived($shipment, $target),
                ShipmentStatus::Closed => $this->assertClosable($shipment),
                default => null,
            };
            $this->assertDates($shipment);

            $shipment->status = $target;
            $shipment->status_reason = $reason;
            $shipment->save();
            if ($target === ShipmentStatus::Cancelled) {
                $this->releaseDrafts($shipment);
            }

            $this->history->record($shipment, 'status_changed', $from->value, $target->value, $reason, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('import_shipment.status_changed', 'imports', $shipment, ['reason' => $reason]);

            return $shipment;
        });
    }

    // --- purchase orders and invoices ------------------------------------------------------------

    public function linkOrder(OrganizationMember $actor, ImportShipment $shipment, PurchaseOrder $order, ?string $rateUlid): ImportShipmentOrder
    {
        return DB::transaction(function () use ($actor, $shipment, $order, $rateUlid): ImportShipmentOrder {
            $shipment = $this->lock($shipment);
            $this->assertAcceptsItems($shipment);
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->organization_id !== $shipment->organization_id || $order->supplier_id !== $shipment->supplier_id) {
                throw ValidationException::withMessages(['purchase_order_id' => 'The purchase order must belong to the shipment\'s supplier.']);
            }
            if (! $order->status->acceptsReceipts()) {
                throw new BusinessRuleViolation('Only approved purchase orders that can still be received can be linked.', 'PURCHASE_ORDER_NOT_RECEIVABLE', ['purchase_order_id' => ['The order is not approved or is already complete.']], 409);
            }
            if (ImportShipmentOrder::query()->where('import_shipment_id', $shipment->id)->where('purchase_order_id', $order->id)->exists()) {
                throw new BusinessRuleViolation('This purchase order is already on the shipment.', 'DUPLICATE_ORDER_LINK', status: 409);
            }

            [$rate, $value] = $this->rateSnapshot($shipment->organization_id, $order->currency_code, $rateUlid, [RateType::PurchaseOrder], 'exchange_rate_id');
            $link = new ImportShipmentOrder([
                'import_shipment_id' => $shipment->id,
                'purchase_order_id' => $order->id,
                'currency_code' => $order->currency_code,
                'exchange_rate_id' => $rate?->id,
                'exchange_rate' => $value,
            ]);
            $link->save();

            $this->history->record($shipment, 'order_linked', null, null, $order->number, (int) $actor->getAuthIdentifier());
            $this->audit->record('import_shipment.order_linked', 'imports', $shipment, [], ['purchase_order' => $order->number, 'currency' => $order->currency_code, 'exchange_rate' => $value]);

            return $link;
        });
    }

    public function unlinkOrder(OrganizationMember $actor, ImportShipment $shipment, PurchaseOrder $order): void
    {
        DB::transaction(function () use ($actor, $shipment, $order): void {
            $shipment = $this->lock($shipment);
            $this->assertAcceptsItems($shipment);
            $link = ImportShipmentOrder::query()->where('import_shipment_id', $shipment->id)->where('purchase_order_id', $order->id)->lockForUpdate()->first()
                ?? throw new BusinessRuleViolation('That purchase order is not on this shipment.', 'NOT_FOUND', status: 404);

            $hasItems = ImportShipmentItem::query()->where('import_shipment_id', $shipment->id)
                ->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->select('id')->where('purchase_order_id', $order->id))->exists();
            $hasReceipts = ImportShipmentGrnLink::query()->where('import_shipment_id', $shipment->id)
                ->whereIn('goods_received_note_id', GoodsReceivedNote::query()->select('id')->where('purchase_order_id', $order->id))->exists();
            if ($hasItems || $hasReceipts) {
                throw new BusinessRuleViolation('Remove the order\'s items and receipt links before unlinking it.', 'ORDER_IN_USE', status: 409);
            }

            $link->delete();
            $this->history->record($shipment, 'order_unlinked', null, null, $order->number, (int) $actor->getAuthIdentifier());
            $this->audit->record('import_shipment.order_unlinked', 'imports', $shipment, ['purchase_order' => $order->number], []);
        });
    }

    public function linkInvoice(OrganizationMember $actor, ImportShipment $shipment, SupplierInvoice $invoice, ?string $rateUlid): ImportShipmentInvoice
    {
        return DB::transaction(function () use ($actor, $shipment, $invoice, $rateUlid): ImportShipmentInvoice {
            $shipment = $this->lock($shipment);
            if (! $shipment->status->isOpen()) {
                throw new BusinessRuleViolation('A closed or cancelled shipment cannot be changed.', 'SHIPMENT_LOCKED', status: 409);
            }
            if ($invoice->organization_id !== $shipment->organization_id || $invoice->supplier_id !== $shipment->supplier_id) {
                throw ValidationException::withMessages(['supplier_invoice_id' => 'The invoice must belong to the shipment\'s supplier.']);
            }
            if (ImportShipmentInvoice::query()->where('import_shipment_id', $shipment->id)->where('supplier_invoice_id', $invoice->id)->exists()) {
                throw new BusinessRuleViolation('This invoice is already linked.', 'DUPLICATE_INVOICE_LINK', status: 409);
            }

            [$rate, $value] = $this->rateSnapshot($shipment->organization_id, $invoice->currency_code, $rateUlid, [RateType::SupplierInvoice], 'exchange_rate_id');
            $link = new ImportShipmentInvoice([
                'import_shipment_id' => $shipment->id,
                'supplier_invoice_id' => $invoice->id,
                'currency_code' => $invoice->currency_code,
                'exchange_rate_id' => $rate?->id,
                'exchange_rate' => $value,
            ]);
            $link->save();

            $this->history->record($shipment, 'invoice_linked', null, null, $invoice->internal_reference, (int) $actor->getAuthIdentifier());
            $this->audit->record('import_shipment.invoice_linked', 'imports', $shipment, [], ['invoice' => $invoice->internal_reference, 'exchange_rate' => $value]);

            return $link;
        });
    }

    public function unlinkInvoice(OrganizationMember $actor, ImportShipment $shipment, SupplierInvoice $invoice): void
    {
        DB::transaction(function () use ($actor, $shipment, $invoice): void {
            $shipment = $this->lock($shipment);
            if (! $shipment->status->isOpen()) {
                throw new BusinessRuleViolation('A closed or cancelled shipment cannot be changed.', 'SHIPMENT_LOCKED', status: 409);
            }
            $link = ImportShipmentInvoice::query()->where('import_shipment_id', $shipment->id)->where('supplier_invoice_id', $invoice->id)->lockForUpdate()->first()
                ?? throw new BusinessRuleViolation('That invoice is not linked to this shipment.', 'NOT_FOUND', status: 404);
            if (ImportShipmentItem::query()->where('import_shipment_id', $shipment->id)->where('supplier_invoice_id', $invoice->id)->exists()
                || ImportShipmentCost::query()->where('import_shipment_id', $shipment->id)->where('supplier_invoice_id', $invoice->id)->where('status', CostStatus::Active->value)->exists()) {
                throw new BusinessRuleViolation('The invoice is used by shipment items or charges.', 'INVOICE_IN_USE', status: 409);
            }
            $link->delete();
            $this->history->record($shipment, 'invoice_unlinked', null, null, $invoice->internal_reference, (int) $actor->getAuthIdentifier());
        });
    }

    // --- items -----------------------------------------------------------------------------------

    /**
     * Adds or changes a shipment item. Quantities are checked against the
     * purchase order line and every other live shipment of the same line,
     * under the line's row lock, so the same quantity cannot ship twice.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveItem(OrganizationMember $actor, ImportShipment $shipment, ?ImportShipmentItem $item, ?PurchaseOrderLine $line, ?SupplierInvoice $invoice, array $data): ImportShipmentItem
    {
        return DB::transaction(function () use ($actor, $shipment, $item, $line, $invoice, $data): ImportShipmentItem {
            $shipment = $this->lock($shipment);
            $this->assertAcceptsItems($shipment);
            $before = $item === null ? [] : $this->itemSnapshot($item);

            if ($item === null) {
                $line ??= throw new LogicException('A new item needs its order line.');
                $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($line->purchase_order_id);
                $link = ImportShipmentOrder::query()->where('import_shipment_id', $shipment->id)->where('purchase_order_id', $order->id)->first();
                if ($link === null) {
                    throw ValidationException::withMessages(['purchase_order_line_id' => 'Link the purchase order to the shipment first.']);
                }
                if (! $order->status->acceptsReceipts()) {
                    throw new BusinessRuleViolation('The purchase order can no longer be received.', 'PURCHASE_ORDER_NOT_RECEIVABLE', status: 409);
                }
                $line = PurchaseOrderLine::query()->lockForUpdate()->findOrFail($line->id);
                if (ImportShipmentItem::query()->where('import_shipment_id', $shipment->id)->where('purchase_order_line_id', $line->id)->exists()) {
                    throw new BusinessRuleViolation('This order line is already on the shipment; change its quantity instead.', 'DUPLICATE_ITEM', status: 409);
                }
                $item = new ImportShipmentItem;
                $item->organization_id = $shipment->organization_id;
                $item->import_shipment_id = $shipment->id;
                $item->line_no = (int) ImportShipmentItem::query()->where('import_shipment_id', $shipment->id)->max('line_no') + 1;
                $item->purchase_order_line_id = $line->id;
                $item->product_id = $line->product_id;
                $item->part_number = $line->part_number;
                $item->description = $line->description;
                $item->unit_code = $line->unit_code;
                $item->quantity_ordered = $line->quantity_ordered;
                $item->currency_code = $order->currency_code;
                $item->unit_price = (string) BigDecimal::of($line->subtotal)->dividedBy($line->quantity_ordered, PurchaseAmounts::SCALE, RoundingMode::HalfUp);
            } else {
                $item = ImportShipmentItem::query()->lockForUpdate()->findOrFail($item->id);
                $line = PurchaseOrderLine::query()->lockForUpdate()->findOrFail($item->purchase_order_line_id);
            }

            $quantity = BigDecimal::of((string) $data['quantity_shipped']);
            $shippedElsewhere = (string) (ImportShipmentItem::query()
                ->where('purchase_order_line_id', $line->id)
                ->where('id', '!=', $item->id ?? 0)
                ->whereIn('import_shipment_id', ImportShipment::query()->select('id')->where('status', '!=', ShipmentStatus::Cancelled->value))
                ->sum('quantity_shipped'));
            $available = BigDecimal::of($line->quantity_ordered)->minus($shippedElsewhere);
            if (! $quantity->isPositive() || $quantity->isGreaterThan($available)) {
                throw new BusinessRuleViolation(
                    "At most {$available->toScale(4)} of {$line->part_number} can still be shipped on this order line.",
                    'QUANTITY_EXCEEDS_ORDER',
                    ['quantity_shipped' => ["The order line has {$available->toScale(4)} left to ship."]],
                );
            }

            if ($invoice !== null && ! ImportShipmentInvoice::query()->where('import_shipment_id', $shipment->id)->where('supplier_invoice_id', $invoice->id)->exists()) {
                throw ValidationException::withMessages(['supplier_invoice_id' => 'Link the invoice to the shipment first.']);
            }
            $item->supplier_invoice_id = $invoice?->id;
            $item->quantity_shipped = (string) $quantity->toScale(4);
            $item->line_value = (string) $quantity->multipliedBy($item->unit_price)->toScale(4, RoundingMode::HalfUp);
            foreach (['supplier_product_reference', 'package_info', 'weight_kg', 'volume_cbm', 'notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    $item->{$field} = $data[$field] === '' ? null : $data[$field];
                }
            }
            $item->save();

            $this->audit->record($before === [] ? 'import_shipment_item.created' : 'import_shipment_item.updated', 'imports', $shipment, $before, $this->itemSnapshot($item), [], (int) $actor->getAuthIdentifier());

            return $item;
        }, attempts: 3);
    }

    public function removeItem(OrganizationMember $actor, ImportShipment $shipment, ImportShipmentItem $item): void
    {
        DB::transaction(function () use ($actor, $shipment, $item): void {
            $shipment = $this->lock($shipment);
            $this->assertAcceptsItems($shipment);
            if (ImportLandedCostCalculation::query()->where('import_shipment_id', $shipment->id)->whereIn('status', [
                CalculationStatus::Draft->value, CalculationStatus::PendingReview->value, CalculationStatus::Approved->value, CalculationStatus::Posted->value,
            ])->exists()) {
                throw new BusinessRuleViolation('Items cannot be removed while a landed-cost calculation is open or posted.', 'LANDED_COST_OPEN', status: 409);
            }
            $snapshot = $this->itemSnapshot($item);
            $item->delete();
            $this->audit->record('import_shipment_item.removed', 'imports', $shipment, $snapshot, [], [], (int) $actor->getAuthIdentifier());
        });
    }

    // --- receipts --------------------------------------------------------------------------------

    public function linkReceipt(OrganizationMember $actor, ImportShipment $shipment, GoodsReceivedNote $note): ImportShipmentGrnLink
    {
        return DB::transaction(function () use ($actor, $shipment, $note): ImportShipmentGrnLink {
            $shipment = $this->lock($shipment);
            if (! $shipment->status->acceptsReceipts()) {
                throw new BusinessRuleViolation('Receipts cannot be linked to a shipment in this status.', 'SHIPMENT_LOCKED', status: 409);
            }
            $note = GoodsReceivedNote::query()->lockForUpdate()->findOrFail($note->id);
            if ($note->organization_id !== $shipment->organization_id) {
                throw ValidationException::withMessages(['goods_received_note_id' => 'The selected receipt does not exist.']);
            }
            if (in_array($note->status, [GoodsReceiptStatus::Cancelled, GoodsReceiptStatus::Reversed], true)) {
                throw new BusinessRuleViolation('A cancelled or reversed receipt cannot be linked.', 'GRN_NOT_LINKABLE', status: 409);
            }
            if (! ImportShipmentOrder::query()->where('import_shipment_id', $shipment->id)->where('purchase_order_id', $note->purchase_order_id)->exists()) {
                throw ValidationException::withMessages(['goods_received_note_id' => 'The receipt\'s purchase order is not linked to this shipment.']);
            }
            if (ImportShipmentGrnLink::query()->where('goods_received_note_id', $note->id)->exists()) {
                throw new BusinessRuleViolation('This receipt is already linked to a shipment.', 'GRN_ALREADY_LINKED', status: 409);
            }
            $itemLines = ImportShipmentItem::query()->where('import_shipment_id', $shipment->id)->pluck('purchase_order_line_id')->all();
            foreach ($note->lines as $line) {
                if (! in_array($line->purchase_order_line_id, $itemLines, true)) {
                    throw new BusinessRuleViolation("Receipt line {$line->line_no} is not an item of this shipment.", 'GRN_LINE_NOT_ON_SHIPMENT', ['goods_received_note_id' => ['Add the product to the shipment first.']]);
                }
            }

            $link = new ImportShipmentGrnLink(['import_shipment_id' => $shipment->id, 'goods_received_note_id' => $note->id, 'linked_by' => (int) $actor->getAuthIdentifier()]);
            $link->save();
            $this->history->record($shipment, 'receipt_linked', null, null, $note->number, (int) $actor->getAuthIdentifier());
            $this->audit->record('import_shipment.receipt_linked', 'imports', $shipment, [], ['goods_received_note' => $note->number]);

            return $link;
        });
    }

    public function unlinkReceipt(OrganizationMember $actor, ImportShipment $shipment, GoodsReceivedNote $note): void
    {
        DB::transaction(function () use ($actor, $shipment, $note): void {
            $shipment = $this->lock($shipment);
            $note = GoodsReceivedNote::query()->lockForUpdate()->findOrFail($note->id);
            $link = ImportShipmentGrnLink::query()->where('import_shipment_id', $shipment->id)->where('goods_received_note_id', $note->id)->lockForUpdate()->first()
                ?? throw new BusinessRuleViolation('That receipt is not linked to this shipment.', 'NOT_FOUND', status: 404);
            if ($note->status === GoodsReceiptStatus::Posted) {
                throw new BusinessRuleViolation('A posted receipt stays linked: its stock was valued with this shipment\'s exchange rate.', 'GRN_POSTED', status: 409);
            }
            $link->delete();
            $this->history->record($shipment, 'receipt_unlinked', null, null, $note->number, (int) $actor->getAuthIdentifier());
        });
    }

    // --- helpers ---------------------------------------------------------------------------------

    public function lock(ImportShipment $shipment): ImportShipment
    {
        return ImportShipment::query()->lockForUpdate()->findOrFail($shipment->id);
    }

    private function assertAcceptsItems(ImportShipment $shipment): void
    {
        if (! $shipment->status->acceptsItems()) {
            throw new BusinessRuleViolation('Items and order links can only change while the shipment is draft, approved or booked.', 'SHIPMENT_LOCKED', status: 409);
        }
    }

    /**
     * @param  list<RateType>  $types
     * @return array{0: ImportExchangeRate|null, 1: string|null}
     */
    private function rateSnapshot(int $organizationId, string $currency, ?string $rateUlid, array $types, string $field): array
    {
        $base = (string) Organization::query()->whereKey($organizationId)->value('base_currency');
        if ($currency === $base) {
            return [null, '1.00000000'];
        }
        $rate = $this->rates->requireApproved($organizationId, $rateUlid, $currency, $types, $field);

        return [$rate, $rate->rate];
    }

    private function assertCancellable(ImportShipment $shipment): void
    {
        $postedReceipt = ImportShipmentGrnLink::query()->where('import_shipment_id', $shipment->id)
            ->whereIn('goods_received_note_id', GoodsReceivedNote::query()->select('id')->where('status', GoodsReceiptStatus::Posted->value))->exists();
        $postedCost = ImportLandedCostCalculation::query()->where('import_shipment_id', $shipment->id)
            ->whereIn('status', [CalculationStatus::Approved->value, CalculationStatus::Posted->value])->exists();
        if ($postedReceipt || $postedCost) {
            throw new BusinessRuleViolation('A shipment with posted receipts or an approved/posted landed cost cannot be cancelled.', 'SHIPMENT_HAS_POSTINGS', status: 409);
        }
    }

    private function assertReceived(ImportShipment $shipment, ShipmentStatus $target): void
    {
        $shipment->load('items');
        $quantities = $this->receiving->quantities($shipment);
        $any = false;
        $all = $quantities !== [];
        foreach ($quantities as $row) {
            $received = BigDecimal::of($row['received']);
            $any = $any || $received->isPositive();
            $all = $all && BigDecimal::of($row['outstanding'])->isZero();
        }
        if ($target === ShipmentStatus::PartiallyReceived && ! $any) {
            throw new BusinessRuleViolation('No linked goods receipt has been posted yet.', 'NOTHING_RECEIVED', status: 409);
        }
        if ($target === ShipmentStatus::FullyReceived && ! $all) {
            throw new BusinessRuleViolation('Some shipped quantities have not been received (posted receipts) yet.', 'QUANTITIES_OUTSTANDING', status: 409);
        }
    }

    /**
     * Closing needs: no outstanding quantity unless the user closes a partially received shipment
     * with a reason, no open calculation and no active charge left out of a posted landed cost.
     */
    private function assertClosable(ImportShipment $shipment): void
    {
        $problems = [];
        $open = ImportLandedCostCalculation::query()->where('import_shipment_id', $shipment->id)
            ->whereIn('status', [CalculationStatus::Draft->value, CalculationStatus::PendingReview->value, CalculationStatus::Approved->value])->exists();
        if ($open) {
            $problems[] = 'a landed-cost calculation is still open (draft, in review or approved but not posted)';
        }
        $unallocated = ImportShipmentCost::query()->where('import_shipment_id', $shipment->id)
            ->where('status', CostStatus::Active->value)->whereNull('landed_cost_calculation_id')
            ->whereIn('capitalization_class', ['capitalized', 'non_recoverable_tax'])->count();
        if ($unallocated > 0) {
            $problems[] = "{$unallocated} capitalised charge(s) are not allocated in a posted landed cost";
        }
        if ($shipment->status === ShipmentStatus::PartiallyReceived) {
            // Closing short is allowed with the reason on the transition; nothing to add here.
        }
        if ($problems !== []) {
            throw new BusinessRuleViolation('The shipment cannot be closed: '.implode('; ', $problems).'.', 'CLOSE_BLOCKED', ['status' => $problems], 409);
        }
    }

    /** Cancelling releases the charges held by a draft calculation. */
    private function releaseDrafts(ImportShipment $shipment): void
    {
        $drafts = ImportLandedCostCalculation::query()->where('import_shipment_id', $shipment->id)
            ->whereIn('status', [CalculationStatus::Draft->value, CalculationStatus::PendingReview->value])->get();
        foreach ($drafts as $draft) {
            ImportShipmentCost::query()->where('landed_cost_calculation_id', $draft->id)->update(['landed_cost_calculation_id' => null]);
            $draft->status = CalculationStatus::Cancelled;
            $draft->status_reason = 'Shipment cancelled';
            $draft->save();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     */
    private function fill(ImportShipment $shipment, array $data, array $fields): void
    {
        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if ($value === '') {
                $value = null;
            }
            if ($field === 'shipment_type' && $value !== null) {
                $value = ShipmentType::from((string) $value);
            }
            if (in_array($field, ['origin_country', 'destination_country'], true) && $value !== null) {
                $value = strtoupper((string) $value);
            }
            $shipment->{$field} = $value;
        }
    }

    private function assertDates(ImportShipment $shipment): void
    {
        $pairs = [['dispatch_date', 'estimated_arrival_date'], ['booking_date', 'dispatch_date']];
        foreach ($pairs as [$earlier, $later]) {
            if ($shipment->{$earlier} !== null && $shipment->{$later} !== null && $shipment->{$later}->lt($shipment->{$earlier})) {
                throw ValidationException::withMessages([$later => 'This date cannot be before '.str_replace('_', ' ', $earlier).'.']);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(ImportShipment $shipment): array
    {
        $values = [];
        foreach ([...self::HEADER_FIELDS, 'supplier_id', 'destination_warehouse_id', 'status'] as $field) {
            $value = $shipment->getAttribute($field);
            $values[$field] = $value instanceof \BackedEnum ? $value->value : ($value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value);
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function itemSnapshot(ImportShipmentItem $item): array
    {
        return [
            'line_no' => $item->line_no, 'part_number' => $item->part_number, 'quantity_shipped' => $item->quantity_shipped,
            'unit_price' => $item->unit_price, 'currency_code' => $item->currency_code, 'weight_kg' => $item->weight_kg, 'volume_cbm' => $item->volume_cbm,
        ];
    }
}
