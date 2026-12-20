<?php

namespace App\Modules\Purchasing\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\PurchaseOrderStatus;
use App\Modules\Purchasing\Enums\RevisionStatus;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\PurchaseOrderRevision;
use App\Modules\Purchasing\Services\PurchaseOrderProgress;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Purchasing\Support\PurchaseAmounts;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierTerms;
use App\Modules\Suppliers\Services\SupplierDirectory;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Purchase orders: draft -> pending approval -> approved (-> received ->
 * closed). A purchase order never touches stock or the supplier account.
 *
 * Rules: only an active supplier may be used for a new or resubmitted order;
 * the supplier terms in force are snapshotted and the order is in the terms
 * currency; the approver must be neither the creator nor the submitter
 * (maker-checker, no override); approved orders change only through a
 * revision that another user approves; received quantities are never erased.
 */
final class ManagePurchaseOrders
{
    private const HEADER_REVISABLE = ['expected_delivery_date', 'supplier_reference', 'internal_reference', 'notes'];

    public function __construct(
        private readonly SupplierDirectory $suppliers,
        private readonly SupplierTermsResolver $terms,
        private readonly PurchasingNumbers $numbers,
        private readonly StatusHistory $history,
        private readonly PurchaseOrderProgress $progress,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated request
     */
    public function create(OrganizationMember $actor, Warehouse $warehouse, array $data): PurchaseOrder
    {
        $organizationId = $actor->organizationId();
        $this->numbers->ensureSeries($organizationId, DocumentType::PurchaseOrder);

        return DB::transaction(function () use ($actor, $warehouse, $data, $organizationId): PurchaseOrder {
            $supplier = $this->suppliers->findUsable($organizationId, (string) $data['supplier_id']);
            $order = new PurchaseOrder;
            $order->organization_id = $organizationId;
            $order->number = $this->numbers->next($organizationId, DocumentType::PurchaseOrder);
            $order->status = PurchaseOrderStatus::Draft;
            $order->created_by = (int) $actor->getAuthIdentifier();
            $this->fillHeader($order, $supplier, $warehouse, $data);
            $order->save();
            $this->replaceLines($order, (array) $data['lines']);

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'created', null, $order->status->value, null, $order->created_by);
            $this->audit->record('purchase_order.created', 'purchasing', $order, [], $this->snapshot($order));

            return $order;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, PurchaseOrder $order, Warehouse $warehouse, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $warehouse, $data): PurchaseOrder {
            $order = $this->lock($order);
            if (! $order->status->isEditable()) {
                throw new BusinessRuleViolation('Only draft or rejected purchase orders can be edited. Use a revision for an approved order.', 'PURCHASE_ORDER_LOCKED', status: 409);
            }
            $before = $this->snapshot($order);
            $supplier = $this->suppliers->findUsable($order->organization_id, (string) $data['supplier_id']);
            $this->fillHeader($order, $supplier, $warehouse, $data);
            $order->save();
            $this->replaceLines($order, (array) $data['lines']);
            $order->refresh();

            $this->audit->record('purchase_order.updated', 'purchasing', $order, $before, $this->snapshot($order), [], (int) $actor->getAuthIdentifier());

            return $order;
        });
    }

    public function submit(OrganizationMember $actor, PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order): PurchaseOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo(PurchaseOrderStatus::PendingApproval);
            if (! $order->lines()->exists()) {
                throw new BusinessRuleViolation('Add at least one line before submitting.', 'PURCHASE_ORDER_EMPTY');
            }
            // The supplier must still be active, and the terms in force are re-snapshotted.
            $supplier = Supplier::query()->findOrFail($order->supplier_id);
            $this->suppliers->usable($supplier);
            $terms = $this->termsFor($supplier, $order->order_date->toDateString());
            if ($terms->currency_code !== $order->currency_code) {
                throw new BusinessRuleViolation('The supplier terms currency has changed; recreate the order in the new currency.', 'TERMS_CURRENCY_CHANGED');
            }

            $action = $order->status === PurchaseOrderStatus::Rejected ? 'resubmitted' : 'submitted';
            $from = $order->status->value;
            $order->supplier_terms_id = $terms->id;
            $order->status = PurchaseOrderStatus::PendingApproval;
            $order->status_reason = null;
            $order->submitted_by = (int) $actor->getAuthIdentifier();
            $order->submitted_at = now();
            $order->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, $action, $from, $order->status->value, null, $order->submitted_by);
            $this->audit->recordUpdate("purchase_order.{$action}", 'purchasing', $order);

            return $order;
        });
    }

    public function approve(OrganizationMember $actor, PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order): PurchaseOrder {
            $order = $this->lock($order);
            if ($order->status->isApprovedFamily()) {
                throw new BusinessRuleViolation('This purchase order has already been approved.', 'PURCHASE_ORDER_ALREADY_APPROVED', status: 409);
            }
            $order->status->assertCanTransitionTo(PurchaseOrderStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            $this->assertNotMaker($order, $actorId);

            $order->status = PurchaseOrderStatus::Approved;
            $order->status_reason = null;
            $order->approved_by = $actorId;
            $order->approved_at = now();
            $order->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'approved', PurchaseOrderStatus::PendingApproval->value, $order->status->value, null, $actorId);
            $this->audit->recordUpdate('purchase_order.approved', 'purchasing', $order);

            return $order;
        });
    }

    public function reject(OrganizationMember $actor, PurchaseOrder $order, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $reason): PurchaseOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo(PurchaseOrderStatus::Rejected);

            $order->status = PurchaseOrderStatus::Rejected;
            $order->status_reason = $reason;
            $order->rejected_by = (int) $actor->getAuthIdentifier();
            $order->rejected_at = now();
            $order->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'rejected', PurchaseOrderStatus::PendingApproval->value, $order->status->value, $reason, $order->rejected_by);
            $this->audit->recordUpdate('purchase_order.rejected', 'purchasing', $order, ['reason' => $reason]);

            return $order;
        });
    }

    /**
     * Cancels the order. Once goods were received the remainder is cancelled;
     * received quantities and stock are untouched. A reason is mandatory after approval.
     */
    public function cancel(OrganizationMember $actor, PurchaseOrder $order, ?string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $reason): PurchaseOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo(PurchaseOrderStatus::Cancelled);
            if ($order->status->isApprovedFamily() && trim((string) $reason) === '') {
                throw ValidationException::withMessages(['reason' => 'Give a reason for cancelling an approved order.']);
            }
            if ($this->hasPendingRevision($order)) {
                throw new BusinessRuleViolation('Decide the pending revision first.', 'REVISION_PENDING', status: 409);
            }

            $from = $order->status->value;
            $order->status = PurchaseOrderStatus::Cancelled;
            $order->status_reason = $reason;
            $order->cancelled_by = (int) $actor->getAuthIdentifier();
            $order->cancelled_at = now();
            $order->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'cancelled', $from, $order->status->value, $reason, $order->cancelled_by);
            $this->audit->recordUpdate('purchase_order.cancelled', 'purchasing', $order, ['reason' => $reason, 'from' => $from]);

            return $order;
        });
    }

    public function close(OrganizationMember $actor, PurchaseOrder $order, ?string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $reason): PurchaseOrder {
            $order = $this->lock($order);
            $order->status->assertCanTransitionTo(PurchaseOrderStatus::Closed);
            if ($this->hasPendingRevision($order)) {
                throw new BusinessRuleViolation('Decide the pending revision first.', 'REVISION_PENDING', status: 409);
            }

            $from = $order->status->value;
            $order->status = PurchaseOrderStatus::Closed;
            $order->status_reason = $reason;
            $order->closed_by = (int) $actor->getAuthIdentifier();
            $order->closed_at = now();
            $order->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'closed', $from, $order->status->value, $reason, $order->closed_by);
            $this->audit->recordUpdate('purchase_order.closed', 'purchasing', $order, ['reason' => $reason, 'from' => $from]);

            return $order;
        });
    }

    /**
     * Proposes a change to an approved order. Nothing changes until another
     * user approves the revision.
     *
     * @param  array<string, mixed>  $data  header fields and lines (see normaliseRevision)
     */
    public function requestRevision(OrganizationMember $actor, PurchaseOrder $order, string $reason, array $data): PurchaseOrderRevision
    {
        return DB::transaction(function () use ($actor, $order, $reason, $data): PurchaseOrderRevision {
            $order = $this->lock($order);
            if (! in_array($order->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived], true)) {
                throw new BusinessRuleViolation('Only approved orders that are not yet fully received can be revised.', 'PURCHASE_ORDER_NOT_REVISABLE', status: 409);
            }
            if ($this->hasPendingRevision($order)) {
                throw new BusinessRuleViolation('A revision is already waiting for a decision.', 'REVISION_PENDING', status: 409);
            }

            $proposed = $this->normaliseRevision($order, $data);
            $revision = new PurchaseOrderRevision([
                'status' => RevisionStatus::Pending,
                'reason' => $reason,
                'proposed' => $proposed,
                'requested_at' => now(),
            ]);
            $revision->organization_id = $order->organization_id;
            $revision->purchase_order_id = $order->id;
            $revision->revision_no = $order->revision_no + 1;
            $revision->requested_by = (int) $actor->getAuthIdentifier();
            $revision->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'revision_requested', $order->status->value, $order->status->value, $reason, $revision->requested_by);
            $this->audit->record('purchase_order.revision_requested', 'purchasing', $order, [], ['revision_no' => $revision->revision_no, 'reason' => $reason, 'proposed' => $proposed]);

            return $revision;
        });
    }

    public function approveRevision(OrganizationMember $actor, PurchaseOrder $order, PurchaseOrderRevision $revision): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $revision): PurchaseOrder {
            $order = $this->lock($order);
            $revision = PurchaseOrderRevision::query()->lockForUpdate()->findOrFail($revision->id);
            if ($revision->status !== RevisionStatus::Pending || $revision->purchase_order_id !== $order->id) {
                throw new BusinessRuleViolation('This revision is no longer waiting for a decision.', 'REVISION_NOT_PENDING', status: 409);
            }
            $actorId = (int) $actor->getAuthIdentifier();
            if ($revision->requested_by === $actorId) {
                throw new BusinessRuleViolation('A revision must be approved by someone other than the person who requested it.', 'SELF_APPROVAL', [], 403);
            }
            if (! in_array($order->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived], true)) {
                throw new BusinessRuleViolation('The order can no longer be revised.', 'PURCHASE_ORDER_NOT_REVISABLE', status: 409);
            }

            // Re-validate against what has been received since the request.
            $proposed = $this->normaliseRevision($order, $revision->proposed);
            $before = $this->orderSnapshot($order);

            foreach (self::HEADER_REVISABLE as $field) {
                if (array_key_exists($field, $proposed['header'])) {
                    $order->{$field} = $proposed['header'][$field];
                }
            }
            $order->revision_no = $revision->revision_no;
            $order->save();
            $this->applyRevisionLines($order, $proposed['lines'], $revision->revision_no);
            $this->recalculate($order);
            $order->save();
            $this->progress->refresh($order);

            $revision->status = RevisionStatus::Approved;
            $revision->before = $before;
            $revision->after = $this->orderSnapshot($order->refresh());
            $revision->decided_by = $actorId;
            $revision->decided_at = now();
            $revision->save();

            $this->history->record(DocumentKind::PurchaseOrder, $order, 'revision_approved', $order->status->value, $order->status->value, $revision->reason, $actorId);
            $this->audit->record('purchase_order.revision_approved', 'purchasing', $order, $before, $revision->after ?? [], ['revision_no' => $revision->revision_no]);

            return $order;
        });
    }

    public function rejectRevision(OrganizationMember $actor, PurchaseOrder $order, PurchaseOrderRevision $revision, string $reason): PurchaseOrder
    {
        return $this->closeRevision($actor, $order, $revision, RevisionStatus::Rejected, $reason);
    }

    public function cancelRevision(OrganizationMember $actor, PurchaseOrder $order, PurchaseOrderRevision $revision, ?string $reason): PurchaseOrder
    {
        return $this->closeRevision($actor, $order, $revision, RevisionStatus::Cancelled, $reason);
    }

    private function closeRevision(OrganizationMember $actor, PurchaseOrder $order, PurchaseOrderRevision $revision, RevisionStatus $to, ?string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $order, $revision, $to, $reason): PurchaseOrder {
            $order = $this->lock($order);
            $revision = PurchaseOrderRevision::query()->lockForUpdate()->findOrFail($revision->id);
            if ($revision->status !== RevisionStatus::Pending || $revision->purchase_order_id !== $order->id) {
                throw new BusinessRuleViolation('This revision is no longer waiting for a decision.', 'REVISION_NOT_PENDING', status: 409);
            }
            $revision->status = $to;
            $revision->decided_by = (int) $actor->getAuthIdentifier();
            $revision->decided_at = now();
            $revision->decision_reason = $reason;
            $revision->save();

            $action = "revision_{$to->value}";
            $this->history->record(DocumentKind::PurchaseOrder, $order, $action, $order->status->value, $order->status->value, $reason, $revision->decided_by);
            $this->audit->record("purchase_order.{$action}", 'purchasing', $order, [], ['revision_no' => $revision->revision_no, 'reason' => $reason]);

            return $order;
        });
    }

    // ---------------------------------------------------------------- helpers

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        return PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
    }

    private function hasPendingRevision(PurchaseOrder $order): bool
    {
        return PurchaseOrderRevision::query()
            ->where('purchase_order_id', $order->id)
            ->where('status', RevisionStatus::Pending)
            ->exists();
    }

    private function assertNotMaker(PurchaseOrder $order, int $actorId): void
    {
        if ($order->created_by === $actorId || $order->submitted_by === $actorId) {
            throw new BusinessRuleViolation('A purchase order must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
        }
    }

    private function termsFor(Supplier $supplier, string $date): SupplierTerms
    {
        $terms = $this->terms->current($supplier, Carbon::parse($date));
        if ($terms === null) {
            throw new BusinessRuleViolation('The supplier has no commercial terms in force.', 'SUPPLIER_TERMS_MISSING');
        }

        return $terms;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillHeader(PurchaseOrder $order, Supplier $supplier, Warehouse $warehouse, array $data): void
    {
        if (! $warehouse->is_active) {
            throw ValidationException::withMessages(['warehouse_id' => 'Choose an active warehouse.']);
        }
        $locationId = null;
        if (! empty($data['warehouse_location_id'])) {
            $location = WarehouseLocation::query()
                ->where('warehouse_id', $warehouse->id)
                ->where('ulid', (string) $data['warehouse_location_id'])
                ->where('is_active', true)
                ->first();
            if ($location === null) {
                throw ValidationException::withMessages(['warehouse_location_id' => 'Choose an active location of this warehouse.']);
            }
            $locationId = $location->id;
        }

        $orderDate = (string) $data['order_date'];
        BusinessDates::assertNotFuture($order->organization_id, $orderDate, 'order_date');
        if (! empty($data['expected_delivery_date']) && $data['expected_delivery_date'] < $orderDate) {
            throw ValidationException::withMessages(['expected_delivery_date' => 'The delivery date cannot be before the order date.']);
        }

        $terms = $this->termsFor($supplier, $orderDate);
        $order->supplier_id = $supplier->id;
        $order->supplier_terms_id = $terms->id;
        $order->currency_code = $terms->currency_code;
        $order->warehouse_id = $warehouse->id;
        $order->branch_id = $warehouse->branch_id;
        $order->warehouse_location_id = $locationId;
        $order->order_date = Carbon::parse($orderDate);
        $order->expected_delivery_date = $data['expected_delivery_date'] ?? null;
        $order->supplier_reference = $data['supplier_reference'] ?? null;
        $order->internal_reference = $data['internal_reference'] ?? null;
        $order->notes = $data['notes'] ?? null;
        $order->status_reason = null;
    }

    /**
     * Rebuilds the lines of a draft or rejected order (nothing refers to them yet).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function replaceLines(PurchaseOrder $order, array $lines): void
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }
        PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->delete();

        $seen = [];
        foreach ($lines as $index => $input) {
            $product = $this->product($order->organization_id, (string) $input['product_id'], "lines.{$index}.product_id");
            if (isset($seen[$product->id])) {
                throw ValidationException::withMessages(["lines.{$index}.product_id" => 'This product is already on the order. Increase its quantity instead.']);
            }
            $seen[$product->id] = true;
            $this->newLine($order, $product, $input, $index + 1, 0, "lines.{$index}");
        }
        $this->recalculate($order);
        $order->save();
    }

    private function product(int $organizationId, string $ulid, string $field): Product
    {
        $product = Product::query()->with('unit')->where('organization_id', $organizationId)->where('ulid', $ulid)->first();
        if ($product === null) {
            throw ValidationException::withMessages([$field => 'The selected product does not exist.']);
        }
        if (! $product->is_active) {
            throw ValidationException::withMessages([$field => "{$product->part_number} is inactive and cannot be ordered."]);
        }

        return $product;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function newLine(PurchaseOrder $order, Product $product, array $input, int $lineNo, int $revisionNo, string $field): PurchaseOrderLine
    {
        $line = new PurchaseOrderLine;
        $line->purchase_order_id = $order->id;
        $line->line_no = $lineNo;
        $line->product_id = $product->id;
        $line->part_number = $product->part_number;
        $line->description = mb_substr($product->description, 0, 255);
        $line->unit_of_measure_id = $product->unit_of_measure_id;
        $line->unit_code = $product->unit->code;
        $line->revision_no_added = $revisionNo;
        $this->fillLine($line, $product, $input, $field);
        $line->save();

        return $line;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function fillLine(PurchaseOrderLine $line, Product $product, array $input, string $field): void
    {
        $quantity = PurchaseAmounts::assertQuantity((string) $input['quantity_ordered'], "{$field}.quantity_ordered");
        if (! $product->unit->allows_decimal && ! $quantity->getFractionalPart()->isZero()) {
            throw ValidationException::withMessages(["{$field}.quantity_ordered" => "Quantities in {$product->unit->name} must be whole numbers."]);
        }
        $price = (string) ($input['unit_price'] ?? '0');
        $discount = (string) ($input['discount_amount'] ?? '0');
        $taxRate = (string) ($input['tax_rate'] ?? '0');
        $amounts = PurchaseAmounts::line((string) $quantity, $price, $discount, $taxRate, $field);

        $line->quantity_ordered = (string) $quantity->toScale(4);
        $line->unit_price = PurchaseAmounts::str(BigDecimal::of($price));
        $line->discount_amount = PurchaseAmounts::str(BigDecimal::of($discount));
        $line->tax_rate = (string) BigDecimal::of($taxRate)->toScale(4);
        $line->tax_reference = $input['tax_reference'] ?? null;
        $line->subtotal = $amounts['subtotal'];
        $line->tax_amount = $amounts['tax_amount'];
        $line->total = $amounts['total'];
        $line->notes = $input['notes'] ?? null;
    }

    private function recalculate(PurchaseOrder $order): void
    {
        $totals = PurchaseAmounts::totals(
            PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get()
                ->map(fn (PurchaseOrderLine $l): array => [
                    'subtotal' => $l->subtotal, 'tax_amount' => $l->tax_amount, 'total' => $l->total, 'discount_amount' => $l->discount_amount,
                ]),
        );
        $order->subtotal = $totals['subtotal'];
        $order->discount_total = $totals['discount_total'];
        $order->tax_total = $totals['tax_total'];
        $order->total = $totals['total'];
    }

    /**
     * Validates a proposed revision against the current order and returns the
     * normalised proposal: header fields and one entry per changed line.
     *
     * @param  array<string, mixed>  $data
     * @return array{header: array<string, mixed>, lines: list<array<string, mixed>>}
     */
    private function normaliseRevision(PurchaseOrder $order, array $data): array
    {
        $header = array_intersect_key((array) ($data['header'] ?? []), array_flip(self::HEADER_REVISABLE));
        $existing = $order->lines()->get()->keyBy('ulid');
        $lines = [];
        $newProducts = [];

        foreach (array_values((array) ($data['lines'] ?? [])) as $index => $input) {
            $field = "lines.{$index}";
            if (! empty($input['line_id'])) {
                /** @var PurchaseOrderLine|null $line */
                $line = $existing->get((string) $input['line_id']);
                if ($line === null) {
                    throw ValidationException::withMessages(["{$field}.line_id" => 'This line does not belong to the order.']);
                }
                if (! empty($input['remove'])) {
                    if (BigDecimal::of($line->quantity_received)->isPositive() || BigDecimal::of($line->quantity_rejected)->isPositive()
                        || BigDecimal::of($line->quantity_invoiced)->isPositive() || $this->lineHasReceipts($line)) {
                        throw new BusinessRuleViolation("{$line->part_number} has been received or invoiced and cannot be removed.", 'LINE_HAS_ACTIVITY', ["{$field}.line_id" => ['Received or invoiced lines cannot be removed.']]);
                    }
                    $lines[] = ['line_id' => $line->ulid, 'remove' => true];

                    continue;
                }
                $quantity = PurchaseAmounts::assertQuantity((string) $input['quantity_ordered'], "{$field}.quantity_ordered");
                $floor = BigDecimal::of($line->quantity_received)->max($line->quantity_invoiced);
                if ($quantity->isLessThan($floor)) {
                    throw new BusinessRuleViolation("{$line->part_number}: the quantity cannot go below what is already received or invoiced ({$floor}).", 'QUANTITY_BELOW_RECEIVED', ["{$field}.quantity_ordered" => ["Cannot be less than {$floor}."]]);
                }
                $lines[] = [
                    'line_id' => $line->ulid,
                    'quantity_ordered' => (string) $quantity->toScale(4),
                    'unit_price' => (string) ($input['unit_price'] ?? $line->unit_price),
                    'discount_amount' => (string) ($input['discount_amount'] ?? $line->discount_amount),
                    'tax_rate' => (string) ($input['tax_rate'] ?? $line->tax_rate),
                    'tax_reference' => $input['tax_reference'] ?? $line->tax_reference,
                    'notes' => $input['notes'] ?? $line->notes,
                ];
            } else {
                $product = $this->product($order->organization_id, (string) ($input['product_id'] ?? ''), "{$field}.product_id");
                if ($existing->contains(fn (PurchaseOrderLine $l) => $l->product_id === $product->id) || isset($newProducts[$product->id])) {
                    throw ValidationException::withMessages(["{$field}.product_id" => 'This product is already on the order.']);
                }
                $newProducts[$product->id] = true;
                $lines[] = [
                    'product_id' => $product->ulid,
                    'quantity_ordered' => (string) PurchaseAmounts::assertQuantity((string) $input['quantity_ordered'], "{$field}.quantity_ordered")->toScale(4),
                    'unit_price' => (string) ($input['unit_price'] ?? '0'),
                    'discount_amount' => (string) ($input['discount_amount'] ?? '0'),
                    'tax_rate' => (string) ($input['tax_rate'] ?? '0'),
                    'tax_reference' => $input['tax_reference'] ?? null,
                    'notes' => $input['notes'] ?? null,
                ];
            }
        }

        if ($lines === [] && $header === []) {
            throw ValidationException::withMessages(['lines' => 'Propose at least one change.']);
        }
        $remaining = $existing->count() - collect($lines)->where('remove', true)->count() + count($newProducts);
        if ($remaining < 1) {
            throw ValidationException::withMessages(['lines' => 'An order must keep at least one line.']);
        }

        return ['header' => $header, 'lines' => $lines];
    }

    private function lineHasReceipts(PurchaseOrderLine $line): bool
    {
        return Schema::hasTable('goods_received_note_lines')
            && DB::table('goods_received_note_lines')->where('purchase_order_line_id', $line->id)->exists();
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     */
    private function applyRevisionLines(PurchaseOrder $order, array $changes, int $revisionNo): void
    {
        $lines = $order->lines()->get()->keyBy('ulid');
        $nextNo = (int) $order->lines()->max('line_no');

        foreach ($changes as $change) {
            if (isset($change['line_id'])) {
                $line = PurchaseOrderLine::query()->lockForUpdate()->findOrFail($lines->get((string) $change['line_id'])?->id);
                if (! empty($change['remove'])) {
                    $line->delete();

                    continue;
                }
                $product = Product::query()->with('unit')->findOrFail($line->product_id);
                $this->fillLine($line, $product, $change, 'lines');
                $line->save();
            } else {
                $product = $this->product($order->organization_id, (string) $change['product_id'], 'lines.product_id');
                $this->newLine($order, $product, $change, ++$nextNo, $revisionNo, 'lines');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(PurchaseOrder $order): array
    {
        return [
            'number' => $order->number,
            'supplier_id' => $order->supplier_id,
            'supplier_terms_id' => $order->supplier_terms_id,
            'warehouse_id' => $order->warehouse_id,
            'order_date' => $order->order_date->toDateString(),
            'expected_delivery_date' => $order->expected_delivery_date?->toDateString(),
            'currency' => $order->currency_code,
            'total' => $order->total,
            'lines' => $order->lines()->count(),
        ];
    }

    /**
     * Full before/after record of an order for the revision history.
     *
     * @return array<string, mixed>
     */
    private function orderSnapshot(PurchaseOrder $order): array
    {
        return [
            'revision_no' => $order->revision_no,
            'expected_delivery_date' => $order->expected_delivery_date?->toDateString(),
            'supplier_reference' => $order->supplier_reference,
            'internal_reference' => $order->internal_reference,
            'notes' => $order->notes,
            'subtotal' => $order->subtotal,
            'discount_total' => $order->discount_total,
            'tax_total' => $order->tax_total,
            'total' => $order->total,
            'lines' => $order->lines()->get()->map(fn (PurchaseOrderLine $l): array => [
                'id' => $l->ulid, 'line_no' => $l->line_no, 'part_number' => $l->part_number,
                'quantity_ordered' => $l->quantity_ordered, 'unit_price' => $l->unit_price,
                'discount_amount' => $l->discount_amount, 'tax_rate' => $l->tax_rate, 'total' => $l->total,
                'quantity_received' => $l->quantity_received,
            ])->all(),
        ];
    }
}
