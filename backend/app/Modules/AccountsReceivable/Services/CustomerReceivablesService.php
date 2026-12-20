<?php

namespace App\Modules\AccountsReceivable\Services;

use App\Modules\Shared\Contracts\CustomerReceivables;
use App\Modules\Shared\Support\Amounts;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * The real CustomerReceivables binding (replaces NoCustomerReceivables).
 * Outstanding = the customer's ledger balance, never below zero: posted
 * invoices less verified payments (cleared cheques only) and posted credit
 * notes. Pending bank transfers and uncleared cheques are not counted as money.
 */
final class CustomerReceivablesService implements CustomerReceivables
{
    public function __construct(private readonly ReceivableLedger $ledger) {}

    public function outstanding(int $organizationId, int $customerId): ?Money
    {
        $currency = DB::table('customers')->where('id', $customerId)->where('organization_id', $organizationId)->value('currency_code');
        if ($currency === null) {
            return null;
        }
        $balance = BigDecimal::of($this->ledger->balance($customerId));
        $outstanding = $balance->isNegative() ? BigDecimal::zero() : $balance;

        return Amounts::parse((string) $outstanding->toScale(4), (string) $currency);
    }

    /** Overdue invoice balance (applied settlements only) as of the given business date. */
    public function overdue(int $customerId, string $asOf): string
    {
        $row = DB::table('customer_invoice_receivables')->where('customer_id', $customerId)->where('due_date', '<', $asOf)
            ->selectRaw('COALESCE(SUM(total - settled_amount), 0) AS overdue')->first();

        return (string) BigDecimal::of((string) $row->overdue)->toScale(4);
    }
}
