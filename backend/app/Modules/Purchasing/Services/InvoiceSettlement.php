<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Purchasing\Enums\SupplierInvoiceStatus;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;

/**
 * The only code that changes supplier_invoices.amount_settled (payments and
 * credit notes applied to an invoice). Callers hold the invoice row lock.
 * The balance can never go negative or above the total: it is checked here
 * and again by a database CHECK constraint.
 */
final class InvoiceSettlement
{
    /**
     * What can still be promised or applied: total - settled - planned allocations of unposted payments.
     */
    public function available(SupplierInvoice $invoice, ?int $ignorePaymentId = null): BigDecimal
    {
        // A locking read sees the latest committed rows. A plain SUM would use the transaction's
        // snapshot (REPEATABLE READ), taken before the invoice lock was granted, and miss
        // allocations committed by a payment that held the lock first.
        $planned = SupplierPaymentAllocation::query()
            ->where('supplier_invoice_id', $invoice->id)
            ->where('status', SupplierPaymentAllocation::PLANNED)
            ->when($ignorePaymentId !== null, fn ($q) => $q->where('supplier_payment_id', '!=', $ignorePaymentId))
            ->lockForUpdate()
            ->pluck('amount')
            ->reduce(fn (BigDecimal $sum, $amount) => $sum->plus((string) $amount), BigDecimal::zero());

        return BigDecimal::of($invoice->total)->minus($invoice->amount_settled)->minus($planned);
    }

    public function assertPayable(SupplierInvoice $invoice): void
    {
        if (! $invoice->status->isPayable()) {
            throw new BusinessRuleViolation("Invoice {$invoice->internal_reference} is {$invoice->status->label()} and cannot receive payments.", 'INVOICE_NOT_PAYABLE', status: 409);
        }
    }

    public function apply(SupplierInvoice $invoice, BigDecimal $amount): void
    {
        $settled = BigDecimal::of($invoice->amount_settled)->plus($amount);
        if ($settled->isGreaterThan($invoice->total) || $settled->isNegative()) {
            throw new BusinessRuleViolation("Invoice {$invoice->internal_reference} cannot be settled beyond its total.", 'INVOICE_OVERPAID', status: 409);
        }
        $invoice->amount_settled = (string) $settled->toScale(4);
        $invoice->status = match (true) {
            $settled->isEqualTo($invoice->total) => SupplierInvoiceStatus::FullyPaid,
            $settled->isPositive() => SupplierInvoiceStatus::PartiallyPaid,
            default => SupplierInvoiceStatus::Posted,
        };
        $invoice->save();
    }
}
