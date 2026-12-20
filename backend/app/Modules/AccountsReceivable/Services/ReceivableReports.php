<?php

namespace App\Modules\AccountsReceivable\Services;

use App\Modules\Inventory\Services\BusinessDates;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Receivable reports, dashboard, statements and ageing. Everything is derived
 * from the subledger (customer_receivable_entries) and the invoice settlement
 * rows with database aggregation; nothing is stored twice. Every query is
 * scoped through ArScope (organisation, branch, representative's customers).
 *
 * Ageing "other balance" = ledger balance - invoice outstanding: positive for
 * debits with no invoice (opening balance, debit adjustments), negative for
 * credits not applied to an invoice (advances, unapplied credit notes, credit
 * adjustments). It is shown separately and never silently assigned to invoices.
 */
final class ReceivableReports
{
    public const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];

    /** @var list<string> */
    public const REPORTS = [
        'receivables-summary', 'outstanding-invoices', 'ageing', 'payments-by-date', 'payments-by-customer', 'payments-by-representative',
        'payments-by-method', 'cash-collections', 'bank-transfer-collections', 'cheque-collections', 'pending-cheque-clearance',
        'dishonoured-cheques', 'pending-bank-verification', 'unallocated-payments', 'customer-advances', 'allocation-history',
        'credit-note-summary', 'unallocated-credits', 'collection-performance', 'daily-collection-summary', 'collection-discrepancies',
        'customer-adjustments', 'overdue-balances', 'credit-utilization',
    ];

    /** @return list<string> */
    public function names(): array
    {
        return self::REPORTS;
    }

    // ---- scoping ---------------------------------------------------------------------------------

    private function scope(OrganizationMember $user, Builder $query, string $table, string $customerColumn = 'customer_id', ?string $branchColumn = 'branch_id'): Builder
    {
        $query->where("{$table}.organization_id", $user->organizationId());
        if ($user->branchId() !== null && $branchColumn !== null) {
            $query->where("{$table}.{$branchColumn}", $user->branchId());
        }
        if (! ArScope::seesAll($user)) {
            $query->whereIn("{$table}.{$customerColumn}", ArScope::customers($user)->select('id'));
        }

        return $query;
    }

    /** @param array<string, mixed> $filters */
    private function customerFilter(Builder $query, string $table, array $filters, string $customerColumn = 'customer_id'): void
    {
        if (! empty($filters['customer_id'])) {
            $query->whereIn("{$table}.{$customerColumn}", DB::table('customers')->select('id')->where('ulid', (string) $filters['customer_id']));
        }
        if (! empty($filters['representative_id'])) {
            $query->whereIn("{$table}.{$customerColumn}", DB::table('customers')->select('id')->whereIn('sales_representative_id', DB::table('sales_representatives')->select('id')->where('ulid', (string) $filters['representative_id'])));
        }
    }

    private function money(mixed $value): string
    {
        return (string) BigDecimal::of((string) ($value ?? '0'))->toScale(4);
    }

    // ---- invoices & ageing -----------------------------------------------------------------------

    /**
     * Invoice-level receivables as of a date (default today). Outstanding as of a past date is rebuilt
     * from allocations that were applied and not yet released on that date.
     *
     * @param  array<string, mixed>  $filters  customer_id, representative_id, as_of, status
     * @return list<array<string, mixed>>
     */
    public function invoiceRows(OrganizationMember $user, array $filters = []): array
    {
        $today = BusinessDates::today($user->organizationId());
        $asOf = (string) ($filters['as_of'] ?? $today);
        $historical = $asOf < $today;
        $timezone = (string) Organization::query()->whereKey($user->organizationId())->value('timezone');
        // End of the as-of business day as a UTC instant (timestamps are stored in UTC).
        $cutoff = Carbon::parse($asOf.' 23:59:59', $timezone)->utc()->toDateTimeString();

        $query = DB::table('customer_invoice_receivables as cir')
            ->join('customers as c', 'c.id', '=', 'cir.customer_id')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'c.sales_representative_id')
            ->where('cir.invoice_date', '<=', $asOf)
            ->select('cir.id', 'cir.number', 'cir.invoice_date', 'cir.due_date', 'cir.total', 'cir.currency_code', 'cir.is_disputed', 'cir.reserved_amount', 'cir.sales_invoice_id',
                'c.ulid as customer_ulid', 'c.code as customer_code', 'c.shop_name as customer_name', 'r.name as representative', 'cir.branch_id');
        if ($historical) {
            $query->selectRaw(
                "cir.total - COALESCE((SELECT SUM(a.amount) FROM customer_allocations a WHERE a.invoice_receivable_id = cir.id AND a.status IN ('applied','released') AND a.applied_at IS NOT NULL AND a.applied_at <= ? AND (a.released_at IS NULL OR a.released_at > ?)), 0) AS outstanding",
                [$cutoff, $cutoff],
            );
        } else {
            $query->selectRaw('cir.total - cir.settled_amount AS outstanding');
        }
        $this->scope($user, $query, 'cir');
        $this->customerFilter($query, 'cir', $filters);
        $query->orderBy('cir.due_date')->orderBy('cir.id');

        $rows = [];
        foreach ($query->get() as $row) {
            $outstanding = BigDecimal::of((string) $row->outstanding);
            $overdue = $outstanding->isPositive() ? max(0, (int) ((strtotime($asOf) - strtotime((string) $row->due_date)) / 86400)) : 0;
            $total = BigDecimal::of((string) $row->total);
            $status = match (true) {
                (bool) $row->is_disputed && $outstanding->isPositive() => 'disputed',
                ! $outstanding->isPositive() => 'paid',
                $overdue > 0 => 'overdue',
                $outstanding->isLessThan($total) => 'partially_paid',
                default => 'unpaid',
            };
            $rows[] = [
                'invoice_receivable_id' => $row->id, 'sales_invoice_id' => $row->sales_invoice_id, 'number' => $row->number,
                'customer_id' => $row->customer_ulid, 'customer_code' => $row->customer_code, 'customer_name' => $row->customer_name,
                'representative' => $row->representative, 'branch_id' => $row->branch_id,
                'invoice_date' => (string) $row->invoice_date, 'due_date' => (string) $row->due_date, 'currency_code' => $row->currency_code,
                'total' => $this->money($row->total), 'outstanding' => $this->money($outstanding), 'reserved' => $this->money($row->reserved_amount),
                'days_overdue' => $overdue, 'bucket' => $this->bucket($outstanding->isPositive() ? $overdue : -1),
                'payment_status' => $status,
            ];
        }
        if (! empty($filters['status'])) {
            $rows = array_values(array_filter($rows, fn (array $r) => $filters['status'] === 'open' ? BigDecimal::of($r['outstanding'])->isPositive() : $r['payment_status'] === $filters['status']));
        }

        return $rows;
    }

    private function bucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue < 0 => 'settled',
            $daysOverdue === 0 => 'current',
            $daysOverdue <= 30 => 'd1_30',
            $daysOverdue <= 60 => 'd31_60',
            $daysOverdue <= 90 => 'd61_90',
            default => 'd90_plus',
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{as_of: string, rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function ageing(OrganizationMember $user, array $filters = []): array
    {
        $today = BusinessDates::today($user->organizationId());
        $asOf = (string) ($filters['as_of'] ?? $today);
        $invoices = $this->invoiceRows($user, $filters + ['as_of' => $asOf]);

        $customers = [];
        foreach ($invoices as $inv) {
            if (! BigDecimal::of($inv['outstanding'])->isPositive()) {
                continue;
            }
            $key = $inv['customer_id'];
            $customers[$key] ??= [
                'customer_id' => $key, 'customer_code' => $inv['customer_code'], 'customer_name' => $inv['customer_name'],
                'representative' => $inv['representative'], 'branch_id' => $inv['branch_id'],
                'total_outstanding' => '0.0000', 'current' => '0.0000', 'd1_30' => '0.0000', 'd31_60' => '0.0000', 'd61_90' => '0.0000', 'd90_plus' => '0.0000',
                'invoices' => [],
            ];
            $customers[$key]['total_outstanding'] = $this->money(BigDecimal::of($customers[$key]['total_outstanding'])->plus($inv['outstanding']));
            $customers[$key][$inv['bucket']] = $this->money(BigDecimal::of($customers[$key][$inv['bucket']])->plus($inv['outstanding']));
            $customers[$key]['invoices'][] = $inv;
        }

        $ledger = $this->ledgerBalances($user, $filters, $asOf);
        foreach ($ledger as $customerUlid => $info) {
            $customers[$customerUlid] ??= [
                'customer_id' => $customerUlid, 'customer_code' => $info['code'], 'customer_name' => $info['name'], 'representative' => $info['representative'], 'branch_id' => null,
                'total_outstanding' => '0.0000', 'current' => '0.0000', 'd1_30' => '0.0000', 'd31_60' => '0.0000', 'd61_90' => '0.0000', 'd90_plus' => '0.0000', 'invoices' => [],
            ];
            $customers[$customerUlid]['ledger_balance'] = $this->money($info['balance']);
            $customers[$customerUlid]['other_balance'] = $this->money(BigDecimal::of($info['balance'])->minus($customers[$customerUlid]['total_outstanding']));
        }
        foreach ($customers as &$c) {
            $c['ledger_balance'] ??= $c['total_outstanding'];
            $c['other_balance'] ??= '0.0000';
        }
        unset($c);

        $totals = array_fill_keys(['total_outstanding', 'current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus', 'ledger_balance', 'other_balance'], BigDecimal::zero());
        foreach ($customers as $c) {
            foreach ($totals as $k => $_) {
                $totals[$k] = $totals[$k]->plus($c[$k]);
            }
        }

        return [
            'as_of' => $asOf,
            'rows' => array_values(array_filter($customers, fn (array $c) => ! BigDecimal::of($c['ledger_balance'])->isZero() || ! BigDecimal::of($c['total_outstanding'])->isZero())),
            'totals' => array_map(fn (BigDecimal $v) => $this->money($v), $totals),
        ];
    }

    /**
     * Ledger balance per customer as of a date.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, array{code: string, name: string, representative: ?string, balance: string}>
     */
    private function ledgerBalances(OrganizationMember $user, array $filters, string $asOf): array
    {
        $query = DB::table('customer_receivable_entries as e')
            ->join('customers as c', 'c.id', '=', 'e.customer_id')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'c.sales_representative_id')
            ->where('e.posting_date', '<=', $asOf)
            ->groupBy('c.id', 'c.ulid', 'c.code', 'c.shop_name', 'r.name')
            ->selectRaw("c.ulid, c.code, c.shop_name, r.name AS representative, SUM(CASE WHEN e.direction = 'debit' THEN e.amount ELSE -e.amount END) AS balance");
        $this->scope($user, $query, 'e');
        $this->customerFilter($query, 'e', $filters);
        $out = [];
        foreach ($query->get() as $row) {
            $out[$row->ulid] = ['code' => $row->code, 'name' => $row->shop_name, 'representative' => $row->representative, 'balance' => $this->money($row->balance)];
        }

        return $out;
    }

    // ---- customer accounts -----------------------------------------------------------------------

    /**
     * One row per customer with a receivable account: balance, overdue, unallocated credit, available credit.
     *
     * @param  array<string, mixed>  $filters  search, representative_id, has_balance
     * @return list<array<string, mixed>>
     */
    public function accounts(OrganizationMember $user, array $filters = []): array
    {
        $today = BusinessDates::today($user->organizationId());
        $query = DB::table('customers as c')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'c.sales_representative_id')
            ->where('c.organization_id', $user->organizationId())
            ->selectRaw("c.id, c.ulid, c.code, c.shop_name, c.owner_name, c.credit_limit, c.credit_period_days, c.currency_code, c.status, r.name AS representative,
                COALESCE((SELECT SUM(CASE WHEN e.direction = 'debit' THEN e.amount ELSE -e.amount END) FROM customer_receivable_entries e WHERE e.customer_id = c.id), 0) AS balance,
                COALESCE((SELECT SUM(CASE WHEN e.entry_type = 'sales_invoice' THEN e.amount ELSE 0 END) FROM customer_receivable_entries e WHERE e.customer_id = c.id), 0) AS invoiced,
                COALESCE((SELECT SUM(CASE WHEN e.entry_type = 'credit_note' THEN e.amount ELSE 0 END) FROM customer_receivable_entries e WHERE e.customer_id = c.id), 0) AS credited,
                COALESCE((SELECT SUM(CASE WHEN e.entry_type = 'payment' THEN e.amount ELSE 0 END) FROM customer_receivable_entries e WHERE e.customer_id = c.id), 0) AS collected,
                COALESCE((SELECT SUM(i.total - i.settled_amount) FROM customer_invoice_receivables i WHERE i.customer_id = c.id), 0) AS invoice_outstanding,
                COALESCE((SELECT SUM(i.total - i.settled_amount) FROM customer_invoice_receivables i WHERE i.customer_id = c.id AND i.due_date < ?), 0) AS overdue", [$today])
            ->orderBy('c.shop_name');
        if (! ArScope::seesAll($user)) {
            $query->whereIn('c.id', ArScope::customers($user)->select('id'));
        }
        if (! empty($filters['representative_id'])) {
            $query->whereIn('c.sales_representative_id', DB::table('sales_representatives')->select('id')->where('ulid', (string) $filters['representative_id']));
        }
        if (! empty($filters['search'])) {
            $like = '%'.addcslashes((string) $filters['search'], '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('c.code', 'like', $like)->orWhere('c.shop_name', 'like', $like)->orWhere('c.owner_name', 'like', $like));
        }

        $rows = [];
        foreach ($query->get() as $r) {
            $balance = BigDecimal::of((string) $r->balance);
            if (! empty($filters['has_balance']) && $balance->isZero()) {
                continue;
            }
            $outstanding = $balance->isNegative() ? BigDecimal::zero() : $balance;
            $limit = BigDecimal::of((string) $r->credit_limit);
            $available = $limit->minus($outstanding);
            $rows[] = [
                'customer_id' => $r->ulid, 'code' => $r->code, 'shop_name' => $r->shop_name, 'owner_name' => $r->owner_name,
                'representative' => $r->representative, 'status' => $r->status, 'currency_code' => $r->currency_code,
                'credit_limit' => $this->money($limit), 'credit_period_days' => (int) $r->credit_period_days,
                'total_invoiced' => $this->money($r->invoiced), 'total_credited' => $this->money($r->credited), 'total_collected' => $this->money($r->collected),
                'outstanding_balance' => $this->money($balance), 'invoice_outstanding' => $this->money($r->invoice_outstanding),
                'unallocated_credit' => $this->money($balance->isNegative() ? $balance->negated() : 0),
                'overdue_balance' => $this->money($r->overdue),
                'available_credit' => $this->money($available->isNegative() ? 0 : $available),
            ];
        }

        return $rows;
    }

    // ---- statement -------------------------------------------------------------------------------

    /**
     * Customer statement. Closing balance equals the ledger balance as of "to".
     *
     * @return array<string, mixed>
     */
    public function statement(OrganizationMember $user, int $customerId, string $from, string $to, string $mode = 'all'): array
    {
        if ($from > $to) {
            throw new BusinessRuleViolation('The statement period is back to front.', 'PERIOD_INVALID', ['to' => ['The end date is before the start date.']]);
        }
        $customer = DB::table('customers')->where('id', $customerId)->where('organization_id', $user->organizationId())->first();
        abort_if($customer === null, 404);
        $organization = Organization::query()->findOrFail($user->organizationId());

        $opening = $this->scalarBalance($customerId, "posting_date < '{$from}'");
        $entries = DB::table('customer_receivable_entries')->where('customer_id', $customerId)
            ->whereBetween('posting_date', [$from, $to])->orderBy('posting_date')->orderBy('id')->get();

        $running = BigDecimal::of($opening);
        $debits = BigDecimal::zero();
        $credits = BigDecimal::zero();
        $lines = [];
        foreach ($entries as $e) {
            $isDebit = $e->direction === 'debit';
            $running = $isDebit ? $running->plus($e->amount) : $running->minus($e->amount);
            $isDebit ? $debits = $debits->plus($e->amount) : $credits = $credits->plus($e->amount);
            $lines[] = [
                'date' => (string) $e->posting_date, 'reference' => $e->number, 'type' => $e->entry_type, 'description' => $e->description,
                'debit' => $isDebit ? $this->money($e->amount) : null, 'credit' => $isDebit ? null : $this->money($e->amount),
                'balance' => $this->money($running), 'due_date' => $e->due_date,
            ];
        }

        $invoices = $this->invoiceRows($user, ['customer_id' => $customer->ulid, 'as_of' => $to, 'status' => 'open']);

        return [
            'company' => ['name' => $organization->name, 'address' => trim(implode(', ', array_filter([$organization->address_line1, $organization->address_line2]))), 'phone' => $organization->phone, 'email' => $organization->email],
            'customer' => ['id' => $customer->ulid, 'code' => $customer->code, 'shop_name' => $customer->shop_name, 'owner_name' => $customer->owner_name, 'address' => trim(implode(', ', array_filter([$customer->address_line1, $customer->address_line2, $customer->city]))), 'phone' => $customer->phone, 'currency_code' => $customer->currency_code],
            'period' => ['from' => $from, 'to' => $to], 'mode' => $mode,
            'opening_balance' => $this->money($opening),
            'lines' => $mode === 'outstanding' ? [] : $lines,
            'outstanding_invoices' => $invoices,
            'total_debits' => $this->money($debits), 'total_credits' => $this->money($credits),
            'closing_balance' => $this->money($running),
        ];
    }

    private function scalarBalance(int $customerId, string $condition): string
    {
        $row = DB::selectOne("SELECT COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount ELSE -amount END), 0) AS b FROM customer_receivable_entries WHERE customer_id = ? AND {$condition}", [$customerId]);

        return $this->money($row->b);
    }

    // ---- dashboard -------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function dashboard(OrganizationMember $user): array
    {
        $today = BusinessDates::today($user->organizationId());
        $invoices = $this->invoiceRows($user, ['as_of' => $today]);
        $sum = fn (array $rows) => $this->money(array_reduce($rows, fn (BigDecimal $c, array $r) => $c->plus($r['outstanding']), BigDecimal::zero()));
        $open = array_values(array_filter($invoices, fn (array $r) => BigDecimal::of($r['outstanding'])->isPositive()));
        $overdue = array_values(array_filter($open, fn (array $r) => $r['days_overdue'] > 0));

        $payments = fn () => $this->scope($user, DB::table('customer_payments as p'), 'p');
        $advances = $payments()->where('p.status', 'verified')->selectRaw('COALESCE(SUM(p.amount - p.allocated_amount), 0) AS v')->value('v');
        $credits = $this->scope($user, DB::table('customer_credit_postings as k'), 'k')->where('k.status', 'posted')->selectRaw('COALESCE(SUM(k.amount - k.allocated_amount), 0) AS v')->value('v');
        $pendingBank = $payments()->where('p.method', 'bank_transfer')->where('p.status', 'submitted')->selectRaw('COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS v')->first();
        $cheques = $payments()->where('p.status', 'pending_clearance')->selectRaw('COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS v')->first();
        $pendingCredit = $this->scope($user, DB::table('customer_credit_notes as n'), 'n')->where('n.status', 'issued')->where('n.financial_posting_status', 'pending_ar_integration')->selectRaw('COUNT(*) AS n, COALESCE(SUM(n.total),0) AS v')->first();
        $pendingInvoices = $this->scope($user, DB::table('sales_invoices as i'), 'i')->where('i.status', 'issued')->where('i.financial_posting_status', 'pending_ar_integration')->selectRaw('COUNT(*) AS n, COALESCE(SUM(i.total),0) AS v')->first();
        $todayCollections = $payments()->where('p.status', 'verified')->where('p.collection_date', $today)->selectRaw('COUNT(*) AS n, COALESCE(SUM(p.amount),0) AS v')->first();
        $recent = $payments()->join('customers as c', 'c.id', '=', 'p.customer_id')->orderByDesc('p.id')->limit(10)
            ->get(['p.ulid', 'p.number', 'p.method', 'p.amount', 'p.status', 'p.collection_date', 'c.shop_name as customer_name']);

        return [
            'as_of' => $today,
            'total_receivables' => $sum($open),
            'overdue' => $sum($overdue),
            'current' => $this->money(BigDecimal::of($sum($open))->minus($sum($overdue))),
            'partially_paid_invoices' => count(array_filter($open, fn ($r) => BigDecimal::of($r['outstanding'])->isLessThan($r['total']))),
            'unpaid_invoices' => count(array_filter($open, fn ($r) => BigDecimal::of($r['outstanding'])->isEqualTo($r['total']))),
            'unallocated_advances' => $this->money($advances),
            'unallocated_credits' => $this->money($credits),
            'pending_bank_verification' => ['count' => (int) $pendingBank->n, 'amount' => $this->money($pendingBank->v)],
            'outstanding_cheques' => ['count' => (int) $cheques->n, 'amount' => $this->money($cheques->v)],
            'pending_credit_notes' => ['count' => (int) $pendingCredit->n, 'amount' => $this->money($pendingCredit->v)],
            'invoices_awaiting_posting' => ['count' => (int) $pendingInvoices->n, 'amount' => $this->money($pendingInvoices->v)],
            'todays_collections' => ['count' => (int) $todayCollections->n, 'amount' => $this->money($todayCollections->v)],
            'recent_payments' => $recent->map(fn ($p) => ['id' => $p->ulid, 'number' => $p->number, 'method' => $p->method, 'amount' => $this->money($p->amount), 'status' => $p->status, 'collection_date' => (string) $p->collection_date, 'customer_name' => $p->customer_name])->all(),
        ];
    }

    // ---- named reports ---------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $filters  date_from, date_to, as_of, customer_id, representative_id, method
     * @return array{name: string, rows: list<array<string, mixed>>, totals: array<string, string>}
     */
    public function run(OrganizationMember $user, string $name, array $filters): array
    {
        if (! in_array($name, self::REPORTS, true)) {
            throw new BusinessRuleViolation('Unknown report.', 'REPORT_UNKNOWN', status: 404);
        }
        if ($name === 'ageing') {
            $ageing = $this->ageing($user, $filters);

            return ['name' => $name, 'rows' => $ageing['rows'], 'totals' => $ageing['totals'], 'as_of' => $ageing['as_of']];
        }

        $rows = match ($name) {
            'receivables-summary' => $this->summaryRows($user, $filters),
            'outstanding-invoices' => $this->invoiceRows($user, $filters + ['status' => 'open']),
            'overdue-balances' => array_values(array_filter($this->accounts($user, $filters), fn ($r) => BigDecimal::of($r['overdue_balance'])->isPositive())),
            'credit-utilization' => array_map(function (array $r) {
                $limit = BigDecimal::of($r['credit_limit']);
                $r['utilization_percent'] = $limit->isPositive() ? (string) BigDecimal::of($r['outstanding_balance'])->multipliedBy(100)->dividedBy($limit, 2, RoundingMode::HalfUp) : null;

                return $r;
            }, $this->accounts($user, $filters)),
            'payments-by-date' => $this->groupPayments($user, $filters, 'p.collection_date', 'date'),
            'payments-by-customer' => $this->groupPayments($user, $filters, 'c.shop_name', 'customer'),
            'payments-by-representative' => $this->groupPayments($user, $filters, "COALESCE(r.name, 'No representative')", 'representative'),
            'payments-by-method' => $this->groupPayments($user, $filters, 'p.method', 'method'),
            'daily-collection-summary' => $this->groupPayments($user, $filters, 'p.collection_date', 'date'),
            'cash-collections' => $this->paymentList($user, $filters + ['method' => 'cash']),
            'bank-transfer-collections' => $this->paymentList($user, $filters + ['method' => 'bank_transfer']),
            'cheque-collections' => $this->paymentList($user, $filters + ['method' => 'cheque']),
            'pending-bank-verification' => $this->paymentList($user, $filters + ['method' => 'bank_transfer', 'status' => 'submitted']),
            'pending-cheque-clearance' => $this->paymentList($user, $filters + ['method' => 'cheque', 'status' => 'pending_clearance']),
            'dishonoured-cheques' => $this->chequeList($user, $filters, 'dishonoured'),
            'unallocated-payments', 'customer-advances' => $this->paymentList($user, $filters + ['status' => 'verified', 'unallocated_only' => true]),
            'allocation-history' => $this->allocationHistory($user, $filters),
            'credit-note-summary' => $this->creditNotes($user, $filters, false),
            'unallocated-credits' => $this->creditNotes($user, $filters, true),
            'collection-performance' => $this->performance($user, $filters),
            'collection-discrepancies' => $this->discrepancies($user, $filters),
            'customer-adjustments' => $this->adjustments($user, $filters),
        };

        $totals = [];
        foreach (['amount', 'outstanding', 'total', 'total_outstanding', 'overdue_balance', 'outstanding_balance', 'unallocated', 'difference', 'count', 'collected'] as $field) {
            if ($rows !== [] && isset($rows[0][$field]) && is_numeric($rows[0][$field])) {
                $totals[$field] = $this->money(array_reduce($rows, fn (BigDecimal $c, array $r) => $c->plus((string) ($r[$field] ?? 0)), BigDecimal::zero()));
            }
        }

        return ['name' => $name, 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function summaryRows(OrganizationMember $user, array $filters): array
    {
        $accounts = $this->accounts($user, $filters);
        $sum = fn (string $f) => $this->money(array_reduce($accounts, fn (BigDecimal $c, array $r) => $c->plus($r[$f]), BigDecimal::zero()));

        return [[
            'customers' => count($accounts), 'total_invoiced' => $sum('total_invoiced'), 'total_credited' => $sum('total_credited'),
            'total_collected' => $sum('total_collected'), 'outstanding_balance' => $sum('outstanding_balance'), 'overdue_balance' => $sum('overdue_balance'),
            'unallocated_credit' => $sum('unallocated_credit'),
        ]];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function groupPayments(OrganizationMember $user, array $filters, string $groupExpr, string $label): array
    {
        $query = $this->scope($user, DB::table('customer_payments as p'), 'p')
            ->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'p.collected_by_representative_id')
            ->where('p.status', 'verified')
            ->groupByRaw($groupExpr)->orderByRaw($groupExpr)
            ->selectRaw("{$groupExpr} AS grp, COUNT(*) AS count, COALESCE(SUM(p.amount), 0) AS amount, COALESCE(SUM(p.allocated_amount), 0) AS allocated");
        $this->paymentFilters($query, $filters);

        return $query->get()->map(fn ($r) => [$label => (string) $r->grp, 'count' => (string) $r->count, 'amount' => $this->money($r->amount), 'allocated' => $this->money($r->allocated), 'unallocated' => $this->money(BigDecimal::of((string) $r->amount)->minus($r->allocated))])->all();
    }

    /** @param array<string, mixed> $filters */
    private function paymentFilters(Builder $query, array $filters): void
    {
        $this->customerFilter($query, 'p', $filters);
        if (! empty($filters['date_from'])) {
            $query->where('p.collection_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('p.collection_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['method'])) {
            $query->where('p.method', $filters['method']);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function paymentList(OrganizationMember $user, array $filters): array
    {
        $query = $this->scope($user, DB::table('customer_payments as p'), 'p')
            ->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'p.collected_by_representative_id')
            ->orderByDesc('p.collection_date')->orderByDesc('p.id')->limit(1000)
            ->select('p.ulid', 'p.number', 'p.method', 'p.status', 'p.amount', 'p.reported_amount', 'p.allocated_amount', 'p.collection_date', 'p.reference', 'c.shop_name', 'c.code', 'r.name as representative');
        $this->paymentFilters($query, $filters);
        if (! empty($filters['status'])) {
            $query->where('p.status', $filters['status']);
        }
        if (! empty($filters['unallocated_only'])) {
            $query->whereRaw('p.amount - p.allocated_amount > 0');
        }

        return $query->get()->map(fn ($p) => [
            'id' => $p->ulid, 'number' => $p->number, 'method' => $p->method, 'status' => $p->status, 'customer_code' => $p->code, 'customer_name' => $p->shop_name,
            'representative' => $p->representative, 'collection_date' => (string) $p->collection_date, 'reference' => $p->reference,
            'amount' => $this->money($p->amount), 'reported_amount' => $this->money($p->reported_amount), 'allocated' => $this->money($p->allocated_amount),
            'unallocated' => $this->money(BigDecimal::of((string) $p->amount)->minus($p->allocated_amount)),
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function chequeList(OrganizationMember $user, array $filters, string $status): array
    {
        $query = DB::table('customer_cheques as q')
            ->join('customer_payments as p', 'p.id', '=', 'q.customer_payment_id')
            ->join('customers as c', 'c.id', '=', 'q.customer_id')
            ->where('q.status', $status)->orderByDesc('q.id')->limit(1000)
            ->select('q.ulid', 'q.cheque_number', 'q.bank_name', 'q.cheque_date', 'q.amount', 'q.status', 'q.status_reason', 'q.dishonoured_on', 'p.number', 'c.shop_name');
        $this->scope($user, $query, 'p');
        $this->paymentFilters($query, $filters);

        return $query->get()->map(fn ($q) => ['id' => $q->ulid, 'payment_number' => $q->number, 'customer_name' => $q->shop_name, 'bank_name' => $q->bank_name, 'cheque_number' => $q->cheque_number, 'cheque_date' => (string) $q->cheque_date, 'amount' => $this->money($q->amount), 'status' => $q->status, 'reason' => $q->status_reason, 'dishonoured_on' => $q->dishonoured_on])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function allocationHistory(OrganizationMember $user, array $filters): array
    {
        $query = DB::table('customer_allocations as a')
            ->join('customer_invoice_receivables as i', 'i.id', '=', 'a.invoice_receivable_id')
            ->join('customers as c', 'c.id', '=', 'a.customer_id')
            ->leftJoin('customer_payments as p', 'p.id', '=', 'a.customer_payment_id')
            ->orderByDesc('a.id')->limit(1000)
            ->select('a.ulid', 'a.amount', 'a.status', 'a.created_at', 'a.release_reason', 'i.number as invoice_number', 'p.number as payment_number', 'c.shop_name');
        $this->scope($user, $query, 'a', 'customer_id', null);
        $this->customerFilter($query, 'a', $filters);
        if (! empty($filters['date_from'])) {
            $query->whereDate('a.created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('a.created_at', '<=', $filters['date_to']);
        }

        return $query->get()->map(fn ($a) => ['id' => $a->ulid, 'customer_name' => $a->shop_name, 'invoice_number' => $a->invoice_number, 'source' => $a->payment_number ?? 'credit note', 'amount' => $this->money($a->amount), 'status' => $a->status, 'created_at' => (string) $a->created_at, 'release_reason' => $a->release_reason])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function creditNotes(OrganizationMember $user, array $filters, bool $unallocatedOnly): array
    {
        $query = DB::table('customer_credit_notes as n')
            ->join('customers as c', 'c.id', '=', 'n.customer_id')
            ->leftJoin('customer_credit_postings as k', 'k.customer_credit_note_id', '=', 'n.id')
            ->where('n.status', 'issued')->orderByDesc('n.id')->limit(1000)
            ->select('n.ulid', 'n.number', 'n.credit_date', 'n.total', 'n.financial_posting_status', 'c.shop_name', 'k.ulid as posting_id', 'k.amount as posted', 'k.allocated_amount', 'k.status as posting_status');
        $this->scope($user, $query, 'n');
        $this->customerFilter($query, 'n', $filters);
        if ($unallocatedOnly) {
            $query->where('k.status', 'posted')->whereRaw('k.amount - k.allocated_amount > 0');
        }

        return $query->get()->map(fn ($n) => [
            'id' => $n->ulid, 'number' => $n->number, 'customer_name' => $n->shop_name, 'credit_date' => (string) $n->credit_date, 'total' => $this->money($n->total),
            'posting_status' => $n->financial_posting_status, 'posting_id' => $n->posting_id,
            'allocated' => $this->money($n->allocated_amount), 'unallocated' => $this->money($n->posted === null ? 0 : BigDecimal::of((string) $n->posted)->minus((string) $n->allocated_amount)),
        ])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function performance(OrganizationMember $user, array $filters): array
    {
        $query = $this->scope($user, DB::table('customer_payments as p'), 'p')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'p.collected_by_representative_id')
            ->whereNotIn('p.status', ['draft', 'rejected'])
            ->groupByRaw("COALESCE(r.name, 'No representative')")
            ->selectRaw("COALESCE(r.name, 'No representative') AS representative, COUNT(*) AS count,
                COALESCE(SUM(p.reported_amount), 0) AS reported,
                COALESCE(SUM(CASE WHEN p.status = 'verified' THEN p.amount ELSE 0 END), 0) AS collected,
                COALESCE(SUM(CASE WHEN p.status IN ('submitted','pending_clearance') THEN p.amount ELSE 0 END), 0) AS pending");
        $this->paymentFilters($query, $filters);

        return $query->get()->map(fn ($r) => ['representative' => $r->representative, 'count' => (string) $r->count, 'reported' => $this->money($r->reported), 'collected' => $this->money($r->collected), 'pending' => $this->money($r->pending)])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function discrepancies(OrganizationMember $user, array $filters): array
    {
        $query = DB::table('customer_collection_discrepancies as d')
            ->join('customer_payments as p', 'p.id', '=', 'd.customer_payment_id')
            ->join('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('sales_representatives as r', 'r.id', '=', 'd.sales_representative_id')
            ->orderByDesc('d.id')->limit(1000)
            ->select('d.ulid', 'd.reported_amount', 'd.received_amount', 'd.difference', 'd.status', 'd.resolution', 'p.number', 'c.shop_name', 'r.name as representative');
        $this->scope($user, $query, 'p');
        $this->customerFilter($query, 'p', $filters);

        return $query->get()->map(fn ($d) => ['id' => $d->ulid, 'payment_number' => $d->number, 'customer_name' => $d->shop_name, 'representative' => $d->representative, 'reported_amount' => $this->money($d->reported_amount), 'received_amount' => $this->money($d->received_amount), 'difference' => $this->money($d->difference), 'status' => $d->status, 'resolution' => $d->resolution])->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function adjustments(OrganizationMember $user, array $filters): array
    {
        $query = DB::table('customer_adjustments as a')->join('customers as c', 'c.id', '=', 'a.customer_id')->orderByDesc('a.id')->limit(1000)
            ->select('a.ulid', 'a.number', 'a.adjustment_type', 'a.amount', 'a.adjustment_date', 'a.reason', 'a.status', 'c.shop_name');
        $this->scope($user, $query, 'a');
        $this->customerFilter($query, 'a', $filters);

        return $query->get()->map(fn ($a) => ['id' => $a->ulid, 'number' => $a->number, 'customer_name' => $a->shop_name, 'type' => $a->adjustment_type, 'amount' => $this->money($a->amount), 'date' => (string) $a->adjustment_date, 'reason' => $a->reason, 'status' => $a->status])->all();
    }
}
