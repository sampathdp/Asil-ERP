<?php

namespace App\Modules\Purchasing\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Inventory\Services\PostingReverser;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Settings\OrganizationSettingKey;
use App\Modules\Organization\Settings\OrganizationSettings;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\GoodsReceivedNoteLine;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Services\PurchaseOrderProgress;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Purchasing\Support\PurchaseAmounts;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Contracts\ReceiptExchangeRates;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Goods received notes. A receipt records what physically arrived against an
 * approved purchase order, split into accepted / rejected / damaged / pending
 * inspection. Only POSTING a receipt changes stock, through StockLedger::post()
 * in the same transaction that updates the purchase order's received
 * quantities; rejected and damaged quantities never become stock.
 *
 * Posting needs: an approved receipt (approver is neither creator nor
 * submitter), an order that still accepts receipts, no pending-inspection
 * quantity, a business date not in the future, an order currency equal to the
 * organisation base currency (no exchange-rate support yet), and accepted
 * quantities within the outstanding quantity plus the configured
 * over-receipt allowance (re-checked under the order's row lock).
 */
final class ManageGoodsReceipts
{
    public function __construct(
        private readonly PurchasingNumbers $numbers,
        private readonly StatusHistory $history,
        private readonly PurchaseOrderProgress $progress,
        private readonly StockLedger $ledger,
        private readonly PostingReverser $reverser,
        private readonly OrganizationSettings $settings,
        private readonly AuditLogger $audit,
        private readonly ReceiptExchangeRates $rates,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(OrganizationMember $actor, PurchaseOrder $order, Warehouse $warehouse, array $data): GoodsReceivedNote
    {
        $this->numbers->ensureSeries($order->organization_id, DocumentType::GoodsReceivedNote);

        return DB::transaction(function () use ($actor, $order, $warehouse, $data): GoodsReceivedNote {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertOrderOpen($order);

            $note = new GoodsReceivedNote;
            $note->organization_id = $order->organization_id;
            $note->number = $this->numbers->next($order->organization_id, DocumentType::GoodsReceivedNote);
            $note->supplier_id = $order->supplier_id;
            $note->purchase_order_id = $order->id;
            $note->status = GoodsReceiptStatus::Draft;
            $note->created_by = (int) $actor->getAuthIdentifier();
            $this->fillHeader($note, $order, $warehouse, $data, $actor);
            $note->save();
            $this->replaceLines($note, $order, (array) $data['lines']);

            $this->history->record(DocumentKind::GoodsReceivedNote, $note, 'created', null, $note->status->value, null, $note->created_by);
            $this->audit->record('goods_receipt.created', 'purchasing', $note, [], $this->snapshot($note));

            return $note;
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(OrganizationMember $actor, GoodsReceivedNote $note, Warehouse $warehouse, array $data): GoodsReceivedNote
    {
        return DB::transaction(function () use ($actor, $note, $warehouse, $data): GoodsReceivedNote {
            $note = $this->lock($note);
            if (! $note->status->isEditable()) {
                throw new BusinessRuleViolation('Only draft receipts can be edited.', 'GRN_LOCKED', status: 409);
            }
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($note->purchase_order_id);
            $this->assertOrderOpen($order);
            $before = $this->snapshot($note);
            $this->fillHeader($note, $order, $warehouse, $data, $actor);
            $note->save();
            $this->replaceLines($note, $order, (array) $data['lines']);
            $note->refresh();

            $this->audit->record('goods_receipt.updated', 'purchasing', $note, $before, $this->snapshot($note), [], (int) $actor->getAuthIdentifier());

            return $note;
        });
    }

    public function submit(OrganizationMember $actor, GoodsReceivedNote $note): GoodsReceivedNote
    {
        return DB::transaction(function () use ($actor, $note): GoodsReceivedNote {
            $note = $this->lock($note);
            $note->status->assertCanTransitionTo(GoodsReceiptStatus::Submitted);
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($note->purchase_order_id);
            $this->assertOrderOpen($order);
            $this->assertQuantities($note, $order);

            $note->status = GoodsReceiptStatus::Submitted;
            $note->submitted_by = (int) $actor->getAuthIdentifier();
            $note->submitted_at = now();
            $note->save();

            $this->history->record(DocumentKind::GoodsReceivedNote, $note, 'submitted', GoodsReceiptStatus::Draft->value, $note->status->value, null, $note->submitted_by);
            $this->audit->recordUpdate('goods_receipt.submitted', 'purchasing', $note);

            return $note;
        });
    }

    public function approve(OrganizationMember $actor, GoodsReceivedNote $note): GoodsReceivedNote
    {
        return DB::transaction(function () use ($actor, $note): GoodsReceivedNote {
            $note = $this->lock($note);
            $note->status->assertCanTransitionTo(GoodsReceiptStatus::Approved);
            $actorId = (int) $actor->getAuthIdentifier();
            if ($note->created_by === $actorId || $note->submitted_by === $actorId) {
                throw new BusinessRuleViolation('A receipt must be approved by someone other than the person who created or submitted it.', 'SELF_APPROVAL', [], 403);
            }

            $note->status = GoodsReceiptStatus::Approved;
            $note->approved_by = $actorId;
            $note->approved_at = now();
            $note->save();

            $this->history->record(DocumentKind::GoodsReceivedNote, $note, 'approved', GoodsReceiptStatus::Submitted->value, $note->status->value, null, $actorId);
            $this->audit->recordUpdate('goods_receipt.approved', 'purchasing', $note);

            return $note;
        });
    }

    public function cancel(OrganizationMember $actor, GoodsReceivedNote $note, ?string $reason): GoodsReceivedNote
    {
        return DB::transaction(function () use ($actor, $note, $reason): GoodsReceivedNote {
            $note = $this->lock($note);
            $note->status->assertCanTransitionTo(GoodsReceiptStatus::Cancelled);

            $from = $note->status->value;
            $note->status = GoodsReceiptStatus::Cancelled;
            $note->status_reason = $reason;
            $note->cancelled_by = (int) $actor->getAuthIdentifier();
            $note->cancelled_at = now();
            $note->save();

            $this->history->record(DocumentKind::GoodsReceivedNote, $note, 'cancelled', $from, $note->status->value, $reason, $note->cancelled_by);
            $this->audit->recordUpdate('goods_receipt.cancelled', 'purchasing', $note, ['reason' => $reason]);

            return $note;
        });
    }

    /**
     * Posts the receipt: stock in, order quantities updated, one transaction.
     */
    public function post(OrganizationMember $actor, GoodsReceivedNote $note): GoodsReceivedNote
    {
        return DB::transaction(function () use ($actor, $note): GoodsReceivedNote {
            // Lock order: receipt -> purchase order -> its lines -> (StockLedger: products, pools, balances).
            $note = $this->lock($note);
            if ($note->status === GoodsReceiptStatus::Posted || $note->status === GoodsReceiptStatus::Reversed) {
                throw new BusinessRuleViolation('This receipt has already been posted.', 'GRN_ALREADY_POSTED', status: 409);
            }
            $note->status->assertCanTransitionTo(GoodsReceiptStatus::Posted);

            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($note->purchase_order_id);
            $this->assertOrderOpen($order);
            $currency = (string) Organization::query()->whereKey($order->organization_id)->value('base_currency');
            // Foreign-currency orders are valued with the approved rate snapshot of the
            // import shipment the receipt is linked to (ADR-049); without one they stay refused.
            $rate = null;
            if ($order->currency_code !== $currency) {
                $rate = $this->rates->rateFor($note->organization_id, $note->id, $order->currency_code);
                if ($rate === null) {
                    throw new BusinessRuleViolation(
                        "The order is in {$order->currency_code} but stock is valued in {$currency}. Link this receipt to an import shipment that holds an approved exchange rate first.",
                        'FX_NOT_SUPPORTED',
                    );
                }
            }
            BusinessDates::assertNotFuture($note->organization_id, $note->received_date->toDateString(), 'received_date');

            $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = $note->lines()->with('product.unit')->get();
            $this->assertQuantities($note, $order, $orderLines, $lines);

            $warehouse = Warehouse::query()->findOrFail($note->warehouse_id);
            $movements = [];
            foreach ($lines as $index => $line) {
                $orderLine = $orderLines->get($line->purchase_order_line_id);
                $accepted = BigDecimal::of($line->quantity_accepted);
                // Re-snapshot the purchase cost from the order line as it stands now.
                $line->unit_cost = $this->netUnitCost($orderLine);
                $line->quantity_ordered = $orderLine->quantity_ordered;
                $line->quantity_previously_received = $orderLine->quantity_received;
                $line->save();

                if ($accepted->isPositive()) {
                    $movements[] = new MovementInstruction(
                        type: MovementType::PurchaseReceipt,
                        productId: $line->product_id,
                        warehouseId: $warehouse->id,
                        locationId: $line->warehouse_location_id,
                        quantity: $accepted,
                        unitCost: $rate === null
                            ? BigDecimal::of($line->unit_cost)
                            : BigDecimal::of($line->unit_cost)->multipliedBy($rate)->toScale(PurchaseAmounts::SCALE, RoundingMode::HalfUp),
                        sourceLineUlid: $line->ulid,
                        field: "lines.{$index}",
                    );
                }
            }

            $posting = null;
            if ($movements !== []) {
                $posting = $this->ledger->post(new PostingInstruction(
                    organizationId: $note->organization_id,
                    warehouseId: $warehouse->id,
                    type: PostingType::PurchaseReceipt,
                    source: $note,
                    referenceNumber: $note->number,
                    transactionDate: $note->received_date->toDateString(),
                    postedBy: (int) $actor->getAuthIdentifier(),
                    movements: $movements,
                    notes: mb_substr("Goods received against {$order->number}".($note->delivery_note_reference ? " / {$note->delivery_note_reference}" : ''), 0, 500),
                ));
            }

            foreach ($lines as $line) {
                $orderLine = $orderLines->get($line->purchase_order_line_id);
                $orderLine->quantity_received = (string) BigDecimal::of($orderLine->quantity_received)->plus($line->quantity_accepted)->toScale(4);
                $orderLine->quantity_rejected = (string) BigDecimal::of($orderLine->quantity_rejected)->plus($line->quantity_rejected)->plus($line->quantity_damaged)->toScale(4);
                $orderLine->save();
            }
            $this->progress->refresh($order->refresh());

            $note->status = GoodsReceiptStatus::Posted;
            $note->posted_by = (int) $actor->getAuthIdentifier();
            $note->posted_at = now();
            $note->stock_posting_id = $posting?->id;
            $note->order_revision_no = $order->revision_no;
            $note->save();

            $this->history->record(DocumentKind::GoodsReceivedNote, $note, 'posted', GoodsReceiptStatus::Approved->value, $note->status->value, null, $note->posted_by);
            $this->audit->recordUpdate('goods_receipt.posted', 'purchasing', $note, [
                'posting' => $posting?->ulid,
                'accepted_lines' => count($movements),
                'order' => $order->number,
            ]);

            return $note;
        }, attempts: 3);
    }

    /**
     * Reverses a posted receipt: stock leaves again, order quantities are restored.
     * Refused when an invoice already bills the receipt or the stock has been used.
     */
    public function reverse(OrganizationMember $actor, GoodsReceivedNote $note, string $reason): GoodsReceivedNote
    {
        $this->numbers->ensureSeries($note->organization_id, DocumentType::StockReversal);

        return DB::transaction(function () use ($actor, $note, $reason): GoodsReceivedNote {
            $note = $this->lock($note);
            if ($note->status === GoodsReceiptStatus::Reversed) {
                throw new BusinessRuleViolation('This receipt has already been reversed.', 'ALREADY_REVERSED', status: 409);
            }
            $note->status->assertCanTransitionTo(GoodsReceiptStatus::Reversed);

            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($note->purchase_order_id);
            $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = $note->lines()->get();

            if (Schema::hasTable('supplier_invoice_lines')
                && DB::table('supplier_invoice_lines')
                    ->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_lines.supplier_invoice_id')
                    ->whereIn('supplier_invoice_lines.goods_received_note_line_id', $lines->pluck('id'))
                    ->whereNotIn('supplier_invoices.status', ['cancelled', 'rejected', 'reversed'])
                    ->exists()) {
                throw new BusinessRuleViolation('An active supplier invoice refers to this receipt. Reverse or cancel the invoice first.', 'GRN_INVOICED', status: 409);
            }

            $reversal = null;
            if ($note->stock_posting_id !== null) {
                $original = StockPosting::query()->findOrFail($note->stock_posting_id);
                $number = $this->numbers->next($note->organization_id, DocumentType::StockReversal);
                $reversal = $this->reverser->reverse($original, $note, $number, (int) $actor->getAuthIdentifier(), $reason);
            }

            foreach ($lines as $line) {
                $orderLine = $orderLines->get($line->purchase_order_line_id);
                $orderLine->quantity_received = (string) BigDecimal::of($orderLine->quantity_received)->minus($line->quantity_accepted)->toScale(4);
                $orderLine->quantity_rejected = (string) BigDecimal::of($orderLine->quantity_rejected)->minus($line->quantity_rejected)->minus($line->quantity_damaged)->toScale(4);
                $orderLine->save();
            }
            $this->progress->refresh($order->refresh());

            $note->status = GoodsReceiptStatus::Reversed;
            $note->status_reason = $reason;
            $note->reversed_by = (int) $actor->getAuthIdentifier();
            $note->reversed_at = now();
            $note->reversal_posting_id = $reversal?->id;
            $note->save();

            $this->history->record(DocumentKind::GoodsReceivedNote, $note, 'reversed', GoodsReceiptStatus::Posted->value, $note->status->value, $reason, $note->reversed_by);
            $this->audit->recordUpdate('goods_receipt.reversed', 'purchasing', $note, ['reason' => $reason, 'reversal_posting' => $reversal?->ulid]);

            return $note;
        }, attempts: 3);
    }

    // ---------------------------------------------------------------- helpers

    private function lock(GoodsReceivedNote $note): GoodsReceivedNote
    {
        return GoodsReceivedNote::query()->lockForUpdate()->findOrFail($note->id);
    }

    private function assertOrderOpen(PurchaseOrder $order): void
    {
        if (! $order->status->acceptsReceipts()) {
            throw new BusinessRuleViolation(
                "Goods can be received only against an approved order that is not fully received (this order is {$order->status->label()}).",
                'PURCHASE_ORDER_NOT_RECEIVABLE',
                ['purchase_order_id' => ['The purchase order does not accept receipts.']],
                409,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillHeader(GoodsReceivedNote $note, PurchaseOrder $order, Warehouse $warehouse, array $data, OrganizationMember $actor): void
    {
        if (! $warehouse->is_active) {
            throw ValidationException::withMessages(['warehouse_id' => 'Choose an active warehouse.']);
        }
        $locationId = null;
        if (! empty($data['warehouse_location_id'])) {
            $location = WarehouseLocation::query()->where('warehouse_id', $warehouse->id)->where('ulid', (string) $data['warehouse_location_id'])->where('is_active', true)->first();
            if ($location === null) {
                throw ValidationException::withMessages(['warehouse_location_id' => 'Choose an active location of this warehouse.']);
            }
            $locationId = $location->id;
        }
        BusinessDates::assertNotFuture($note->organization_id, (string) $data['received_date'], 'received_date');

        $note->warehouse_id = $warehouse->id;
        $note->branch_id = $warehouse->branch_id;
        $note->warehouse_location_id = $locationId;
        $note->received_date = Carbon::parse((string) $data['received_date']);
        $note->delivery_note_reference = $data['delivery_note_reference'] ?? null;
        $note->received_by = (int) $actor->getAuthIdentifier();
        $note->notes = $data['notes'] ?? null;
        $note->order_revision_no = $order->revision_no;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function replaceLines(GoodsReceivedNote $note, PurchaseOrder $order, array $lines): void
    {
        GoodsReceivedNoteLine::query()->where('goods_received_note_id', $note->id)->delete();
        $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get()->keyBy('ulid');
        $seen = [];
        $lineNo = 0;

        foreach ($lines as $index => $input) {
            $field = "lines.{$index}";
            /** @var PurchaseOrderLine|null $orderLine */
            $orderLine = $orderLines->get((string) $input['purchase_order_line_id']);
            if ($orderLine === null) {
                throw ValidationException::withMessages(["{$field}.purchase_order_line_id" => 'This line does not belong to the purchase order.']);
            }
            if (isset($seen[$orderLine->id])) {
                throw ValidationException::withMessages(["{$field}.purchase_order_line_id" => 'This order line is already listed on the receipt.']);
            }
            $seen[$orderLine->id] = true;

            $accepted = $this->qty($input['quantity_accepted'] ?? '0', "{$field}.quantity_accepted");
            $rejected = $this->qty($input['quantity_rejected'] ?? '0', "{$field}.quantity_rejected");
            $damaged = $this->qty($input['quantity_damaged'] ?? '0', "{$field}.quantity_damaged");
            $pending = $this->qty($input['quantity_pending_inspection'] ?? '0', "{$field}.quantity_pending_inspection");
            $received = $accepted->plus($rejected)->plus($damaged)->plus($pending);
            if (! $received->isPositive()) {
                throw ValidationException::withMessages(["{$field}.quantity_accepted" => 'Enter a received quantity greater than zero.']);
            }
            $product = $orderLine->product()->with('unit')->firstOrFail();
            if (! $product->unit->allows_decimal && ! $received->getFractionalPart()->isZero()) {
                throw ValidationException::withMessages(["{$field}.quantity_accepted" => "Quantities in {$product->unit->name} must be whole numbers."]);
            }
            if (($rejected->isPositive() || $damaged->isPositive()) && trim((string) ($input['inspection_notes'] ?? '')) === '') {
                throw ValidationException::withMessages(["{$field}.inspection_notes" => 'Explain the rejected or damaged quantity.']);
            }

            $locationId = null;
            if (! empty($input['warehouse_location_id'])) {
                $location = WarehouseLocation::query()->where('warehouse_id', $note->warehouse_id)->where('ulid', (string) $input['warehouse_location_id'])->where('is_active', true)->first();
                if ($location === null) {
                    throw ValidationException::withMessages(["{$field}.warehouse_location_id" => 'Choose an active location of the receiving warehouse.']);
                }
                $locationId = $location->id;
            }

            $row = new GoodsReceivedNoteLine;
            $row->goods_received_note_id = $note->id;
            $row->line_no = ++$lineNo;
            $row->purchase_order_line_id = $orderLine->id;
            $row->product_id = $orderLine->product_id;
            $row->unit_of_measure_id = $orderLine->unit_of_measure_id;
            $row->unit_code = $orderLine->unit_code;
            $row->warehouse_location_id = $locationId ?? $note->warehouse_location_id;
            $row->quantity_ordered = $orderLine->quantity_ordered;
            $row->quantity_previously_received = $orderLine->quantity_received;
            $row->quantity_received = (string) $received->toScale(4);
            $row->quantity_accepted = (string) $accepted->toScale(4);
            $row->quantity_rejected = (string) $rejected->toScale(4);
            $row->quantity_damaged = (string) $damaged->toScale(4);
            $row->quantity_pending_inspection = (string) $pending->toScale(4);
            $row->unit_cost = $this->netUnitCost($orderLine);
            $row->inspection_notes = $input['inspection_notes'] ?? null;
            $row->rejection_disposition = $input['rejection_disposition'] ?? null;
            $row->save();
        }

        if ($lineNo === 0) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }
        $this->assertQuantities($note, $order);
    }

    private function qty(mixed $value, string $field): BigDecimal
    {
        $value = BigDecimal::of((string) $value);
        if ($value->isNegative() || $value->strippedOfTrailingZeros()->getScale() > PurchaseAmounts::SCALE) {
            throw ValidationException::withMessages([$field => 'Enter a quantity of zero or more with at most 4 decimals.']);
        }

        return $value;
    }

    /** Net unit cost: line subtotal (discount applied, tax excluded) divided by the ordered quantity. */
    private function netUnitCost(PurchaseOrderLine $line): string
    {
        return (string) BigDecimal::of($line->subtotal)->dividedBy($line->quantity_ordered, PurchaseAmounts::SCALE, RoundingMode::HalfUp);
    }

    /**
     * Quantity rules against the order: nothing beyond the outstanding quantity
     * plus the allowance, and a posted receipt has no uninspected goods.
     *
     * @param  Collection<int, PurchaseOrderLine>|null  $orderLines
     * @param  Collection<int, GoodsReceivedNoteLine>|null  $lines
     */
    private function assertQuantities(GoodsReceivedNote $note, PurchaseOrder $order, $orderLines = null, $lines = null): void
    {
        $posting = $orderLines !== null && $note->status === GoodsReceiptStatus::Approved;
        $orderLines ??= PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get()->keyBy('id');
        $lines ??= $note->lines()->get();
        $bps = (int) $this->settings->get(Organization::query()->findOrFail($order->organization_id), OrganizationSettingKey::PurchaseOverReceiptBps);

        foreach ($lines as $index => $line) {
            $orderLine = $orderLines->get($line->purchase_order_line_id);
            $allowed = BigDecimal::of($orderLine->quantity_ordered)
                ->multipliedBy(BigDecimal::of(10000 + $bps))->dividedBy(10000, 4, RoundingMode::Down)
                ->minus($orderLine->quantity_received);
            $allowed = $allowed->isNegative() ? BigDecimal::zero() : $allowed;
            $field = "lines.{$index}";

            if (BigDecimal::of($line->quantity_accepted)->isGreaterThan($allowed) || BigDecimal::of($line->quantity_received)->isGreaterThan($allowed)) {
                throw new BusinessRuleViolation(
                    "{$orderLine->part_number}: {$line->quantity_received} received but only {$allowed} may still be received against the order.",
                    'OVER_RECEIPT',
                    ["{$field}.quantity_accepted" => ["At most {$allowed} may still be received."]],
                );
            }
            if ($posting && BigDecimal::of($line->quantity_pending_inspection)->isPositive()) {
                throw new BusinessRuleViolation(
                    "{$orderLine->part_number} is still pending inspection. Record the outcome before posting.",
                    'INSPECTION_PENDING',
                    ["{$field}.quantity_pending_inspection" => ['Inspection must be completed before posting.']],
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(GoodsReceivedNote $note): array
    {
        return [
            'number' => $note->number,
            'purchase_order_id' => $note->purchase_order_id,
            'warehouse_id' => $note->warehouse_id,
            'received_date' => $note->received_date->toDateString(),
            'delivery_note_reference' => $note->delivery_note_reference,
            'lines' => $note->lines()->get()->map(fn (GoodsReceivedNoteLine $l): array => [
                'po_line' => $l->purchase_order_line_id,
                'accepted' => $l->quantity_accepted,
                'rejected' => $l->quantity_rejected,
                'damaged' => $l->quantity_damaged,
                'pending' => $l->quantity_pending_inspection,
            ])->all(),
        ];
    }
}
