<?php

namespace App\Modules\Sales\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Sales\Enums\DispatchStatus;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesInvoiceStatus;
use App\Modules\Sales\Enums\SalesOrderStatus;
use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\Models\SalesDispatchItem;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderItem;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesLinePricer;
use App\Modules\Sales\Services\SalesNumbers;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\System\Enums\DocumentType;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sales invoices bill DISPATCHED quantities only. Creating an invoice holds
 * the quantities (so two invoices can never bill the same dispatched units);
 * cancelling releases them. Prices are the order line's snapshots.
 *
 * Financial boundary (ADR-055): the invoice is an operational document.
 * financial_posting_status stays 'pending_ar_integration' until Stage 2.8
 * binds the receivables contract; nothing here writes a ledger, payment or
 * journal entry.
 *
 * Lock order: order -> dispatch items (ascending id) -> order items (ascending id).
 */
final class ManageSalesInvoices
{
    public function __construct(
        private readonly SalesNumbers $numbers,
        private readonly SalesHistory $history,
        private readonly ManageSalesOrders $orders,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  invoice_date, notes, lines[{dispatch_line_id, quantity}]
     */
    public function create(OrganizationMember $actor, SalesOrder $order, array $data): SalesInvoice
    {
        $this->numbers->ensureSeries($order->organization_id, DocumentType::Invoice);

        return DB::transaction(function () use ($actor, $order, $data): SalesInvoice {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($order->status, SalesOrderStatus::fulfilment(), true)) {
                throw new BusinessRuleViolation('Only approved orders with dispatched goods can be invoiced.', 'ORDER_NOT_INVOICABLE', status: 409);
            }
            $customer = Customer::query()->findOrFail($order->customer_id);
            $date = (string) $data['invoice_date'];
            BusinessDates::assertNotFuture($order->organization_id, $date, 'invoice_date');

            $lines = (array) $data['lines'];
            $ids = SalesDispatchItem::query()->whereIn('ulid', array_column($lines, 'dispatch_line_id'))->orderBy('id')->pluck('id')->all();
            $dispatchItems = SalesDispatchItem::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('ulid');
            $orderItems = SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $dispatches = SalesDispatch::query()->whereIn('id', $dispatchItems->pluck('sales_dispatch_id')->unique())->get()->keyBy('id');

            $invoice = new SalesInvoice;
            $invoice->organization_id = $order->organization_id;
            $invoice->branch_id = $order->branch_id;
            $invoice->number = $this->numbers->next($order->organization_id, DocumentType::Invoice);
            $invoice->sales_order_id = $order->id;
            $invoice->customer_id = $customer->id;
            $invoice->customer_code = $order->customer_code;
            $invoice->customer_name = $order->customer_name;
            $invoice->billing_address = $order->delivery_address;
            $invoice->sales_representative_id = $order->sales_representative_id;
            $invoice->warehouse_id = $order->warehouse_id;
            $invoice->payment_terms = $order->payment_terms;
            $invoice->credit_period_days = $order->payment_terms === PaymentTerms::Credit ? $customer->credit_period_days : 0;
            $invoice->invoice_date = Carbon::parse($date);
            $invoice->due_date = Carbon::parse($date)->addDays($invoice->credit_period_days);
            $invoice->currency_code = $order->currency_code;
            $invoice->notes = $data['notes'] ?? null;
            $invoice->status = SalesInvoiceStatus::Draft;
            $invoice->financial_posting_status = 'pending_ar_integration';
            $invoice->created_by = (int) $actor->getAuthIdentifier();
            $invoice->save();

            $subtotal = BigDecimal::zero();
            $perDispatchItem = [];
            foreach ($lines as $index => $line) {
                $field = "lines.{$index}";
                /** @var SalesDispatchItem|null $dispatchItem */
                $dispatchItem = $dispatchItems->get((string) $line['dispatch_line_id']);
                $dispatch = $dispatchItem === null ? null : $dispatches->get($dispatchItem->sales_dispatch_id);
                if ($dispatchItem === null || $dispatch === null || $dispatch->sales_order_id !== $order->id) {
                    throw new BusinessRuleViolation('The dispatch line does not belong to this order.', 'LINE_NOT_ON_ORDER', ["{$field}.dispatch_line_id" => ['Unknown dispatch line.']]);
                }
                if ($dispatch->status !== DispatchStatus::Posted) {
                    throw new BusinessRuleViolation('Only posted dispatches can be invoiced.', 'DISPATCH_NOT_POSTED', ["{$field}.dispatch_line_id" => ['The dispatch is not posted.']], 409);
                }
                $quantity = BigDecimal::of((string) $line['quantity']);
                if (! $quantity->isPositive()) {
                    throw new BusinessRuleViolation('The quantity must be greater than zero.', 'QUANTITY_INVALID', ["{$field}.quantity" => ['Enter a quantity above zero.']]);
                }
                $perDispatchItem[$dispatchItem->id] = ($perDispatchItem[$dispatchItem->id] ?? BigDecimal::zero())->plus($quantity);
                $remaining = BigDecimal::of($dispatchItem->quantity)->minus($dispatchItem->quantity_invoiced);
                if ($perDispatchItem[$dispatchItem->id]->isGreaterThan($remaining)) {
                    throw new BusinessRuleViolation("Only {$remaining->toScale(4)} of this dispatch line is left to invoice.", 'OVER_INVOICE', ["{$field}.quantity" => ["Only {$remaining->toScale(4)} left to invoice."]], 409);
                }
                /** @var SalesOrderItem $item */
                $item = $orderItems->get($dispatchItem->sales_order_item_id);
                $dispatchItem->quantity_invoiced = (string) BigDecimal::of($dispatchItem->quantity_invoiced)->plus($quantity)->toScale(4);
                $dispatchItem->save();
                $item->quantity_invoiced = (string) BigDecimal::of($item->quantity_invoiced)->plus($quantity)->toScale(4);
                $item->save();

                $total = SalesLinePricer::lineTotal($quantity, $item->unit_price);
                $row = new SalesInvoiceItem([
                    'line_no' => $index + 1,
                    'part_number' => $item->part_number,
                    'description' => $item->description,
                    'unit_code' => $item->unit_code,
                    'quantity' => (string) $quantity->toScale(4),
                    'list_price' => $item->list_price,
                    'unit_price' => $item->unit_price,
                    'tax_snapshot' => $item->tax_snapshot,
                    'line_total' => (string) $total,
                ]);
                $row->sales_invoice_id = $invoice->id;
                $row->sales_dispatch_item_id = $dispatchItem->id;
                $row->sales_order_item_id = $item->id;
                $row->product_id = $item->product_id;
                $row->save();
                $subtotal = $subtotal->plus($total);
            }
            $invoice->subtotal = (string) $subtotal->toScale(4);
            $invoice->tax_total = '0.0000'; // no tax rules are configured or invented
            $invoice->total = (string) $subtotal->toScale(4);
            $invoice->save();

            $this->afterQuantityChange($order, $actor, "Invoice {$invoice->number} created");
            $this->history->record(SalesDocumentKind::Invoice, $invoice, 'created', null, $invoice->status->value, null, $invoice->created_by);
            $this->audit->record('sales_invoice.created', 'sales', $invoice, [], ['number' => $invoice->number, 'order' => $order->number, 'total' => $invoice->total]);

            return $invoice;
        }, attempts: 3);
    }

    public function issue(OrganizationMember $actor, SalesInvoice $invoice): SalesInvoice
    {
        return DB::transaction(function () use ($actor, $invoice): SalesInvoice {
            $invoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $invoice->status->assertCanTransitionTo(SalesInvoiceStatus::Issued);
            $invoice->status = SalesInvoiceStatus::Issued;
            $invoice->issued_by = (int) $actor->getAuthIdentifier();
            $invoice->issued_at = now();
            $invoice->save();
            $this->history->record(SalesDocumentKind::Invoice, $invoice, 'issued', SalesInvoiceStatus::Draft->value, $invoice->status->value, null, $invoice->issued_by);
            $this->audit->recordUpdate('sales_invoice.issued', 'sales', $invoice);

            return $invoice;
        });
    }

    /** Cancel and release the held quantities for re-invoicing. Refused once goods were returned against it. */
    public function cancel(OrganizationMember $actor, SalesInvoice $invoice, string $reason): SalesInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SalesInvoice {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail(SalesInvoice::query()->whereKey($invoice->id)->value('sales_order_id'));
            $invoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $invoice->status->assertCanTransitionTo(SalesInvoiceStatus::Cancelled);
            if (! in_array($invoice->financial_posting_status, ['pending_ar_integration', 'reversed'], true)) {
                throw new BusinessRuleViolation('This invoice has been posted to receivables and can only be reversed there.', 'INVOICE_POSTED', status: 409);
            }
            $lines = SalesInvoiceItem::query()->where('sales_invoice_id', $invoice->id)->orderBy('sales_dispatch_item_id')->get();
            if ($lines->contains(fn (SalesInvoiceItem $l) => BigDecimal::of($l->quantity_returned)->isPositive())) {
                throw new BusinessRuleViolation('Goods have been returned against this invoice, so it cannot be cancelled.', 'INVOICE_HAS_RETURNS', status: 409);
            }
            $dispatchItems = SalesDispatchItem::query()->whereIn('id', $lines->pluck('sales_dispatch_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $orderItems = SalesOrderItem::query()->whereIn('id', $lines->pluck('sales_order_item_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($lines as $line) {
                $d = $dispatchItems->get($line->sales_dispatch_item_id);
                $d->quantity_invoiced = (string) BigDecimal::of($d->quantity_invoiced)->minus($line->quantity)->toScale(4);
                $d->save();
                $o = $orderItems->get($line->sales_order_item_id);
                $o->quantity_invoiced = (string) BigDecimal::of($o->quantity_invoiced)->minus($line->quantity)->toScale(4);
                $o->save();
            }

            $from = $invoice->status->value;
            $invoice->status = SalesInvoiceStatus::Cancelled;
            $invoice->status_reason = $reason;
            $invoice->cancelled_by = (int) $actor->getAuthIdentifier();
            $invoice->cancelled_at = now();
            $invoice->save();
            $this->afterQuantityChange($order, $actor, "Invoice {$invoice->number} cancelled");
            $this->history->record(SalesDocumentKind::Invoice, $invoice, 'cancelled', $from, $invoice->status->value, $reason, $invoice->cancelled_by);
            $this->audit->recordUpdate('sales_invoice.cancelled', 'sales', $invoice, ['reason' => $reason]);

            return $invoice;
        });
    }

    /** Mark a fully invoiced order as completed. */
    public function completeOrder(OrganizationMember $actor, SalesOrder $order): SalesOrder
    {
        return DB::transaction(function () use ($actor, $order): SalesOrder {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);
            $order->status->assertCanTransitionTo(SalesOrderStatus::Completed);
            if ($order->status !== SalesOrderStatus::Invoiced) {
                throw new BusinessRuleViolation('Only fully invoiced orders can be completed.', 'ORDER_NOT_INVOICED', status: 409);
            }
            $from = $order->status->value;
            $order->status = SalesOrderStatus::Completed;
            $order->save();
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'completed', $from, $order->status->value, null, (int) $actor->getAuthIdentifier());
            $this->audit->recordUpdate('sales_order.completed', 'sales', $order);

            return $order;
        });
    }

    private function afterQuantityChange(SalesOrder $order, OrganizationMember $actor, string $reference): void
    {
        $from = $order->status->value;
        $this->orders->refreshStatus($order->refresh());
        if ($order->status->value !== $from) {
            $this->history->record(SalesDocumentKind::SalesOrder, $order, 'invoicing_changed', $from, $order->status->value, $reference, (int) $actor->getAuthIdentifier());
        }
    }
}
