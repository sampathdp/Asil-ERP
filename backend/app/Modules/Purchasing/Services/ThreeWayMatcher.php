<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Settings\OrganizationSettingKey;
use App\Modules\Organization\Settings\OrganizationSettings;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use App\Modules\Purchasing\Enums\MatchStatus;
use App\Modules\Purchasing\Models\PurchaseOrderLine;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierInvoiceLine;
use App\Modules\Purchasing\Models\SupplierInvoiceMatch;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Purchase order <-> goods received <-> supplier invoice matching.
 *
 * Findings (codes): NO_PURCHASE_ORDER, PRODUCT_NOT_ON_ORDER, QTY_EXCEEDS_ORDERED,
 * QTY_EXCEEDS_RECEIVED, GRN_NOT_POSTED, PRICE_VARIANCE, DISCOUNT_VARIANCE,
 * TAX_VARIANCE, TOTAL_EXCEEDS_ORDER, OTHER_CHARGES.
 *
 * Tolerances are organisation settings in basis points (purchasing.price_tolerance_bps,
 * purchasing.quantity_tolerance_bps), 0 by default: any difference is a finding.
 * The matcher only reports; accepting a variance is an explicit approval.
 */
final class ThreeWayMatcher
{
    public function __construct(private readonly OrganizationSettings $settings) {}

    /**
     * @return list<array{line: SupplierInvoiceLine|null, code: string, message: string, expected: string|null, actual: string|null}>
     */
    public function evaluate(SupplierInvoice $invoice): array
    {
        $organization = Organization::query()->findOrFail($invoice->organization_id);
        $priceBps = (int) $this->settings->get($organization, OrganizationSettingKey::PurchasePriceToleranceBps);
        $qtyBps = (int) $this->settings->get($organization, OrganizationSettingKey::PurchaseQuantityToleranceBps);
        $findings = [];
        $add = function (?SupplierInvoiceLine $line, string $code, string $message, ?string $expected = null, ?string $actual = null) use (&$findings): void {
            $findings[] = ['line' => $line, 'code' => $code, 'message' => $message, 'expected' => $expected, 'actual' => $actual];
        };

        $lines = $invoice->lines()->with(['orderLine', 'receiptLine.note', 'product'])->get();
        $order = $invoice->order;

        if ($order === null) {
            $add(null, 'NO_PURCHASE_ORDER', 'The invoice is not linked to a purchase order.');
        }

        // Quantity on this invoice per order line (an invoice may split a line).
        $thisInvoice = [];
        foreach ($lines as $line) {
            if ($line->purchase_order_line_id !== null) {
                $thisInvoice[$line->purchase_order_line_id] = ($thisInvoice[$line->purchase_order_line_id] ?? BigDecimal::zero())->plus($line->quantity);
            }
        }

        foreach ($lines as $line) {
            $orderLine = $line->orderLine;
            if ($order !== null && $orderLine === null) {
                $onOrder = $line->product_id !== null && PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->where('product_id', $line->product_id)->exists();
                $add($line, 'PRODUCT_NOT_ON_ORDER', $onOrder
                    ? "{$line->description} is on the order but the invoice line is not linked to it."
                    : "{$line->description} is not on the purchase order.");

                continue;
            }
            if ($orderLine === null) {
                continue;
            }

            $invoiced = BigDecimal::of($orderLine->quantity_invoiced)->plus($thisInvoice[$orderLine->id]);
            $orderedLimit = $this->withTolerance($orderLine->quantity_ordered, $qtyBps);
            if ($invoiced->isGreaterThan($orderedLimit)) {
                $add($line, 'QTY_EXCEEDS_ORDERED', "{$orderLine->part_number}: {$invoiced} invoiced in total but {$orderLine->quantity_ordered} ordered.", $orderLine->quantity_ordered, (string) $invoiced);
            }
            $receivedLimit = $this->withTolerance($orderLine->quantity_received, $qtyBps);
            if ($invoiced->isGreaterThan($receivedLimit)) {
                $add($line, 'QTY_EXCEEDS_RECEIVED', "{$orderLine->part_number}: {$invoiced} invoiced in total but only {$orderLine->quantity_received} received and accepted.", $orderLine->quantity_received, (string) $invoiced);
            }
            if ($line->receiptLine !== null && $line->receiptLine->note->status !== GoodsReceiptStatus::Posted) {
                $add($line, 'GRN_NOT_POSTED', "{$orderLine->part_number}: the referenced receipt {$line->receiptLine->note->number} is not posted.");
            }

            $price = BigDecimal::of($orderLine->unit_price);
            $priceLimit = $price->multipliedBy($priceBps)->dividedBy(10000, 4, RoundingMode::Down);
            if (BigDecimal::of($line->unit_price)->minus($price)->abs()->isGreaterThan($priceLimit)) {
                $add($line, 'PRICE_VARIANCE', "{$orderLine->part_number}: invoiced at {$line->unit_price}, ordered at {$orderLine->unit_price}.", $orderLine->unit_price, $line->unit_price);
            }

            $orderDiscountPerUnit = BigDecimal::of($orderLine->discount_amount)->dividedBy($orderLine->quantity_ordered, 4, RoundingMode::HalfUp);
            $invoiceDiscountPerUnit = BigDecimal::of($line->discount_amount)->dividedBy($line->quantity, 4, RoundingMode::HalfUp);
            if ($invoiceDiscountPerUnit->minus($orderDiscountPerUnit)->abs()->isGreaterThan($priceLimit)) {
                $add($line, 'DISCOUNT_VARIANCE', "{$orderLine->part_number}: discount per unit {$invoiceDiscountPerUnit} differs from the order ({$orderDiscountPerUnit}).", (string) $orderDiscountPerUnit, (string) $invoiceDiscountPerUnit);
            }
            if (! BigDecimal::of($line->tax_rate)->isEqualTo($orderLine->tax_rate)) {
                $add($line, 'TAX_VARIANCE', "{$orderLine->part_number}: tax rate {$line->tax_rate}% differs from the order ({$orderLine->tax_rate}%).", $orderLine->tax_rate, $line->tax_rate);
            }
        }

        if ($order !== null) {
            $previous = SupplierInvoice::query()
                ->where('purchase_order_id', $order->id)
                ->whereKeyNot($invoice->id)
                ->whereIn('status', ['posted', 'partially_paid', 'fully_paid'])
                ->sum('total');
            $cumulative = BigDecimal::of((string) $previous)->plus($invoice->total)->minus($invoice->other_charges);
            if ($cumulative->isGreaterThan($this->withTolerance($order->total, $priceBps))) {
                $add(null, 'TOTAL_EXCEEDS_ORDER', "Invoiced goods total {$cumulative} exceeds the approved purchase amount {$order->total}.", $order->total, (string) $cumulative);
            }
        }

        if (BigDecimal::of($invoice->other_charges)->isPositive()) {
            $add(null, 'OTHER_CHARGES', "The invoice includes other charges of {$invoice->other_charges} that are not on the order.", '0.0000', $invoice->other_charges);
        }

        return $findings;
    }

    /**
     * Runs the match, stores the findings and returns the resulting status.
     * Disputed and exception-approved invoices keep their status.
     */
    public function run(SupplierInvoice $invoice): MatchStatus
    {
        $findings = $this->evaluate($invoice);

        SupplierInvoiceMatch::query()->where('supplier_invoice_id', $invoice->id)->delete();
        foreach ($findings as $finding) {
            $row = new SupplierInvoiceMatch([
                'check_code' => $finding['code'],
                'message' => mb_substr($finding['message'], 0, 500),
                'expected' => $finding['expected'],
                'actual' => $finding['actual'],
            ]);
            $row->supplier_invoice_id = $invoice->id;
            $row->supplier_invoice_line_id = $finding['line']?->id;
            $row->save();
        }

        if (in_array($invoice->match_status, [MatchStatus::Disputed, MatchStatus::ApprovedWithException], true) && $findings !== []) {
            $status = $invoice->match_status;
        } else {
            $status = $findings === [] ? MatchStatus::Matched : MatchStatus::MatchedWithVariance;
        }
        $invoice->match_status = $status;
        $invoice->matched_at = now();
        $invoice->save();

        return $status;
    }

    private function withTolerance(string $quantity, int $bps): BigDecimal
    {
        return BigDecimal::of($quantity)->multipliedBy(10000 + $bps)->dividedBy(10000, 4, RoundingMode::Down);
    }
}
