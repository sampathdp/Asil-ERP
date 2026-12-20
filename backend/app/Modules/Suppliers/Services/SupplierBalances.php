<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Shared\Casts\MoneyCast;
use App\Modules\Suppliers\Enums\LedgerDirection;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Balances and statements derived from the immutable ledger entries. Balance
 * is "owed to the supplier": positive = we owe them, negative = they owe us
 * (for example an advance payment).
 *
 * available() is false until a stage has enabled at least one entry type or
 * the account already has entries, so screens show "not available yet"
 * instead of a misleading zero.
 */
final class SupplierBalances
{
    public function __construct(private readonly SupplierLedger $ledger) {}

    public function available(SupplierAccount $account): bool
    {
        return $this->ledger->enabledEntryTypes() !== [] || $account->entries()->exists();
    }

    /**
     * Net payable, optionally only entries before a date (exclusive) or up to a date (inclusive).
     */
    public function balance(SupplierAccount $account, ?string $before = null, ?string $through = null): Money
    {
        $query = SupplierLedgerEntry::query()->where('supplier_account_id', $account->id);
        if ($before !== null) {
            $query->where('entry_date', '<', $before);
        }
        if ($through !== null) {
            $query->where('entry_date', '<=', $through);
        }

        $sum = $query->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) AS net")->value('net');

        return Money::of((string) $sum, $account->currency_code, MoneyCast::context(), RoundingMode::Unnecessary);
    }

    /**
     * @return LengthAwarePaginator<int, SupplierLedgerEntry>
     */
    public function transactions(SupplierAccount $account, ?string $from, ?string $to, int $perPage): LengthAwarePaginator
    {
        $query = SupplierLedgerEntry::query()->where('supplier_account_id', $account->id);
        if ($from !== null) {
            $query->where('entry_date', '>=', $from);
        }
        if ($to !== null) {
            $query->where('entry_date', '<=', $to);
        }

        return $query->orderByDesc('entry_date')->orderByDesc('id')->paginate($perPage);
    }

    /**
     * Statement for a period: the balance brought forward, each entry with a
     * running balance (oldest first), and the closing balance.
     *
     * @return array{opening: Money, closing: Money, lines: list<array{entry: SupplierLedgerEntry, running: Money}>}
     */
    public function statement(SupplierAccount $account, string $from, string $to): array
    {
        $opening = $this->balance($account, before: $from);
        $running = $opening;
        $lines = [];

        $entries = SupplierLedgerEntry::query()
            ->where('supplier_account_id', $account->id)
            ->whereBetween('entry_date', [$from, $to])
            ->orderBy('entry_date')->orderBy('id')
            ->get();

        foreach ($entries as $entry) {
            $running = $entry->direction === LedgerDirection::Credit ? $running->plus($entry->amount) : $running->minus($entry->amount);
            $lines[] = ['entry' => $entry, 'running' => $running];
        }

        return ['opening' => $opening, 'closing' => $running, 'lines' => $lines];
    }
}
