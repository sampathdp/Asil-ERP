<?php

namespace App\Modules\AccountsReceivable\Services;

use App\Modules\AccountsReceivable\Models\InvoiceReceivable;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;

/**
 * Moves money between an invoice's "reserved" (planned allocations) and
 * "settled" (applied allocations) columns. Callers hold the source row lock
 * (payment or credit posting) and pass invoices locked in ascending id order;
 * CHECK constraints are the last line of defence against over-allocation.
 */
final class InvoiceSettlement
{
    /**
     * @param  list<int>  $ids
     * @return Collection<int, InvoiceReceivable> keyed by id, locked
     */
    public function lock(array $ids): Collection
    {
        sort($ids);

        return InvoiceReceivable::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    public function reserve(InvoiceReceivable $invoice, string $amount): void
    {
        $this->assertFits($invoice, $amount);
        $invoice->reserved_amount = (string) BigDecimal::of($invoice->reserved_amount)->plus($amount)->toScale(4);
        $invoice->save();
    }

    public function settleDirect(InvoiceReceivable $invoice, string $amount): void
    {
        $this->assertFits($invoice, $amount);
        $invoice->settled_amount = (string) BigDecimal::of($invoice->settled_amount)->plus($amount)->toScale(4);
        $invoice->save();
    }

    /** Planned -> applied. */
    public function settleReserved(InvoiceReceivable $invoice, string $amount): void
    {
        $invoice->reserved_amount = (string) BigDecimal::of($invoice->reserved_amount)->minus($amount)->toScale(4);
        $invoice->settled_amount = (string) BigDecimal::of($invoice->settled_amount)->plus($amount)->toScale(4);
        $invoice->save();
    }

    public function releaseReserved(InvoiceReceivable $invoice, string $amount): void
    {
        $invoice->reserved_amount = (string) BigDecimal::of($invoice->reserved_amount)->minus($amount)->toScale(4);
        $invoice->save();
    }

    public function releaseSettled(InvoiceReceivable $invoice, string $amount): void
    {
        $invoice->settled_amount = (string) BigDecimal::of($invoice->settled_amount)->minus($amount)->toScale(4);
        $invoice->save();
    }

    private function assertFits(InvoiceReceivable $invoice, string $amount): void
    {
        if (BigDecimal::of($amount)->isGreaterThan($invoice->allocatable())) {
            throw new BusinessRuleViolation(
                "Invoice {$invoice->number} has only {$invoice->allocatable()} left to allocate.",
                'ALLOCATION_EXCEEDS_INVOICE',
                ['allocations' => ["Invoice {$invoice->number} has only {$invoice->allocatable()} left to allocate."]],
                409,
            );
        }
    }
}
