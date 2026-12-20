<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Purchasing\PurchasingPermissions as P;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Purchasing reports. Each is calculated from the document tables (never from
 * stored balances) and scoped to the user's organisation. Lists are paginated
 * and carry meta.totals over every matching row. Money columns need
 * purchasing_reports.view_costs (order/receipt/price figures) or
 * purchasing_reports.view_financials (invoices, payments, ageing, credit notes);
 * the financial reports are refused without the latter.
 *
 * Common filters: supplier_id, date_from, date_to, status, warehouse_id (orders and receipts).
 */
class PurchasingReportController extends Controller
{
    private const TERMINAL_ORDER = ['draft', 'pending_approval', 'rejected', 'cancelled', 'closed'];

    /** Purchase orders with their status and values. */
    public function orders(Request $request): JsonResponse
    {
        $q = $this->orderQuery($request)
            ->select('purchase_orders.ulid as id', 'purchase_orders.number', 'suppliers.name as supplier', 'purchase_orders.order_date', 'purchase_orders.expected_delivery_date', 'purchase_orders.status', 'purchase_orders.currency_code', 'purchase_orders.total');
        $this->dates($q, $request, 'purchase_orders.order_date');
        $this->status($q, $request, 'purchase_orders.status');

        return $this->page($request, $q, ['total'], $this->costs($request), 'purchase_orders.id');
    }

    /** Order lines still waiting for goods (approved or partly received). */
    public function outstandingOrders(Request $request): JsonResponse
    {
        $q = $this->orderQuery($request)
            ->join('purchase_order_lines', 'purchase_order_lines.purchase_order_id', '=', 'purchase_orders.id')
            ->whereNotIn('purchase_orders.status', self::TERMINAL_ORDER)
            ->whereColumn('purchase_order_lines.quantity_received', '<', 'purchase_order_lines.quantity_ordered')
            ->select('purchase_orders.ulid as id', 'purchase_orders.number', 'suppliers.name as supplier', 'purchase_orders.expected_delivery_date', 'purchase_order_lines.part_number', 'purchase_order_lines.quantity_ordered', 'purchase_order_lines.quantity_received')
            ->selectRaw('(purchase_order_lines.quantity_ordered - purchase_order_lines.quantity_received) as quantity_outstanding')
            ->selectRaw('(purchase_orders.expected_delivery_date < CURDATE()) as is_late');
        $this->dates($q, $request, 'purchase_orders.order_date');

        return $this->page($request, $q, [], true, 'purchase_order_lines.id');
    }

    /** Goods received notes. */
    public function receipts(Request $request): JsonResponse
    {
        $q = DB::table('goods_received_notes')
            ->join('suppliers', 'suppliers.id', '=', 'goods_received_notes.supplier_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'goods_received_notes.purchase_order_id')
            ->where('goods_received_notes.organization_id', $this->org($request))
            ->whereIn('goods_received_notes.warehouse_id', InventoryScope::warehouseIds($request->user())->toBase())
            ->select('goods_received_notes.ulid as id', 'goods_received_notes.number', 'suppliers.name as supplier', 'purchase_orders.number as order_number', 'goods_received_notes.received_date', 'goods_received_notes.status');
        $this->common($q, $request, 'goods_received_notes', 'received_date');

        return $this->page($request, $q, [], true, 'goods_received_notes.id');
    }

    /** Received quantity not yet invoiced (accepted goods on posted receipts). */
    public function pendingInvoices(Request $request): JsonResponse
    {
        $q = DB::table('purchase_order_lines')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->where('purchase_orders.organization_id', $this->org($request))
            ->whereIn('purchase_orders.warehouse_id', InventoryScope::warehouseIds($request->user())->toBase())
            ->whereColumn('purchase_order_lines.quantity_invoiced', '<', 'purchase_order_lines.quantity_received')
            ->select('purchase_orders.ulid as id', 'purchase_orders.number', 'suppliers.name as supplier', 'purchase_order_lines.part_number', 'purchase_order_lines.quantity_received', 'purchase_order_lines.quantity_invoiced')
            ->selectRaw('(purchase_order_lines.quantity_received - purchase_order_lines.quantity_invoiced) as quantity_uninvoiced');
        if ($s = $request->input('filter.supplier_id')) {
            $q->where('suppliers.ulid', $s);
        }

        return $this->page($request, $q, [], true, 'purchase_order_lines.id');
    }

    /** Supplier invoices. */
    public function invoices(Request $request): JsonResponse
    {
        $q = $this->invoiceQuery($request);
        $this->dates($q, $request, 'supplier_invoices.invoice_date');
        $this->status($q, $request, 'supplier_invoices.status');
        if ($m = $request->input('filter.match_status')) {
            $q->where('supplier_invoices.match_status', $m);
        }

        return $this->page($request, $q, ['total', 'amount_settled', 'outstanding'], true, 'supplier_invoices.id');
    }

    /** Payable invoices past their due date. */
    public function overdueInvoices(Request $request): JsonResponse
    {
        $q = $this->invoiceQuery($request)->whereIn('supplier_invoices.status', ['posted', 'partially_paid'])->whereRaw('supplier_invoices.due_date < CURDATE()')
            ->selectRaw('DATEDIFF(CURDATE(), supplier_invoices.due_date) as days_overdue');

        return $this->page($request, $q, ['outstanding'], true, 'supplier_invoices.id');
    }

    /** Outstanding payables per supplier in age buckets (current, 1-30, 31-60, 61-90, 90+ days past due). */
    public function ageing(Request $request): JsonResponse
    {
        $this->financials($request);
        $out = '(supplier_invoices.total - supplier_invoices.amount_settled)';
        $q = DB::table('supplier_invoices')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_invoices.supplier_id')
            ->where('supplier_invoices.organization_id', $this->org($request))
            ->whereIn('supplier_invoices.status', ['posted', 'partially_paid'])
            ->groupBy('suppliers.id', 'suppliers.ulid', 'suppliers.name', 'supplier_invoices.currency_code')
            ->select('suppliers.ulid as id', 'suppliers.name as supplier', 'supplier_invoices.currency_code')
            ->selectRaw("SUM(CASE WHEN supplier_invoices.due_date >= CURDATE() THEN {$out} ELSE 0 END) as current_bucket")
            ->selectRaw("SUM(CASE WHEN DATEDIFF(CURDATE(), supplier_invoices.due_date) BETWEEN 1 AND 30 THEN {$out} ELSE 0 END) as days_1_30")
            ->selectRaw("SUM(CASE WHEN DATEDIFF(CURDATE(), supplier_invoices.due_date) BETWEEN 31 AND 60 THEN {$out} ELSE 0 END) as days_31_60")
            ->selectRaw("SUM(CASE WHEN DATEDIFF(CURDATE(), supplier_invoices.due_date) BETWEEN 61 AND 90 THEN {$out} ELSE 0 END) as days_61_90")
            ->selectRaw("SUM(CASE WHEN DATEDIFF(CURDATE(), supplier_invoices.due_date) > 90 THEN {$out} ELSE 0 END) as days_over_90")
            ->selectRaw("SUM({$out}) as outstanding");
        if ($s = $request->input('filter.supplier_id')) {
            $q->where('suppliers.ulid', $s);
        }

        return $this->grouped($request, $q, ['current_bucket', 'days_1_30', 'days_31_60', 'days_61_90', 'days_over_90', 'outstanding']);
    }

    /** Supplier payments. */
    public function payments(Request $request): JsonResponse
    {
        $this->financials($request);
        $q = DB::table('supplier_payments')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_payments.supplier_id')
            ->where('supplier_payments.organization_id', $this->org($request))
            ->select('supplier_payments.ulid as id', 'supplier_payments.number', 'suppliers.name as supplier', 'supplier_payments.payment_date', 'supplier_payments.method', 'supplier_payments.status', 'supplier_payments.currency_code', 'supplier_payments.amount', 'supplier_payments.allocated_amount');
        $this->common($q, $request, 'supplier_payments', 'payment_date');
        if ($m = $request->input('filter.method')) {
            $q->where('supplier_payments.method', $m);
        }

        return $this->page($request, $q, ['amount', 'allocated_amount'], true, 'supplier_payments.id');
    }

    /** Cheque payments and where each stands. */
    public function cheques(Request $request): JsonResponse
    {
        $this->financials($request);
        $q = DB::table('supplier_payments')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_payments.supplier_id')
            ->where('supplier_payments.organization_id', $this->org($request))->where('supplier_payments.method', 'cheque')
            ->select('supplier_payments.ulid as id', 'supplier_payments.number', 'suppliers.name as supplier', 'supplier_payments.cheque_date', 'supplier_payments.cheque_status', 'supplier_payments.cheque_status_reason', 'supplier_payments.status', 'supplier_payments.amount');
        $this->common($q, $request, 'supplier_payments', 'payment_date');
        if ($c = $request->input('filter.cheque_status')) {
            $q->where('supplier_payments.cheque_status', $c);
        }

        return $this->page($request, $q, ['amount'], true, 'supplier_payments.id');
    }

    /** Payable balance per supplier from posted invoices, credit notes and payments. */
    public function payablesBySupplier(Request $request): JsonResponse
    {
        $this->financials($request);
        $q = DB::table('supplier_invoices')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_invoices.supplier_id')
            ->where('supplier_invoices.organization_id', $this->org($request))
            ->whereIn('supplier_invoices.status', ['posted', 'partially_paid', 'fully_paid'])
            ->groupBy('suppliers.id', 'suppliers.ulid', 'suppliers.name', 'supplier_invoices.currency_code')
            ->select('suppliers.ulid as id', 'suppliers.name as supplier', 'supplier_invoices.currency_code')
            ->selectRaw('SUM(supplier_invoices.total) as invoiced')->selectRaw('SUM(supplier_invoices.amount_settled) as settled')
            ->selectRaw('SUM(supplier_invoices.total - supplier_invoices.amount_settled) as outstanding');

        return $this->grouped($request, $q, ['invoiced', 'settled', 'outstanding']);
    }

    /** Purchase value per supplier (posted invoices) in a period. */
    public function supplierPurchases(Request $request): JsonResponse
    {
        $this->financials($request);
        $q = DB::table('supplier_invoices')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_invoices.supplier_id')
            ->where('supplier_invoices.organization_id', $this->org($request))
            ->whereIn('supplier_invoices.status', ['posted', 'partially_paid', 'fully_paid'])
            ->groupBy('suppliers.id', 'suppliers.ulid', 'suppliers.name', 'supplier_invoices.currency_code')
            ->select('suppliers.ulid as id', 'suppliers.name as supplier', 'supplier_invoices.currency_code')
            ->selectRaw('COUNT(*) as invoice_count')->selectRaw('SUM(supplier_invoices.total) as total_purchases');
        $this->dates($q, $request, 'supplier_invoices.invoice_date');

        return $this->grouped($request, $q, ['total_purchases']);
    }

    /** Three-way matching findings (price, quantity and total variances) on invoices. */
    public function priceVariances(Request $request): JsonResponse
    {
        $this->financials($request);
        $q = DB::table('supplier_invoice_matches')
            ->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_matches.supplier_invoice_id')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_invoices.supplier_id')
            ->where('supplier_invoices.organization_id', $this->org($request))
            ->select('supplier_invoices.ulid as id', 'supplier_invoices.internal_reference', 'supplier_invoices.invoice_number', 'suppliers.name as supplier', 'supplier_invoice_matches.check_code', 'supplier_invoice_matches.message', 'supplier_invoice_matches.expected', 'supplier_invoice_matches.actual');
        $this->dates($q, $request, 'supplier_invoices.invoice_date');
        if ($s = $request->input('filter.supplier_id')) {
            $q->where('suppliers.ulid', $s);
        }
        if ($c = $request->input('filter.check_code')) {
            $q->where('supplier_invoice_matches.check_code', $c);
        }

        return $this->page($request, $q, [], true, 'supplier_invoice_matches.id');
    }

    /** Rejected or damaged goods recorded on receipts. */
    public function rejectedGoods(Request $request): JsonResponse
    {
        $q = DB::table('goods_received_note_lines')
            ->join('goods_received_notes', 'goods_received_notes.id', '=', 'goods_received_note_lines.goods_received_note_id')
            ->join('suppliers', 'suppliers.id', '=', 'goods_received_notes.supplier_id')
            ->join('products', 'products.id', '=', 'goods_received_note_lines.product_id')
            ->where('goods_received_notes.organization_id', $this->org($request))
            ->whereIn('goods_received_notes.warehouse_id', InventoryScope::warehouseIds($request->user())->toBase())
            ->where(fn (Builder $w) => $w->where('goods_received_note_lines.quantity_rejected', '>', 0)->orWhere('goods_received_note_lines.quantity_damaged', '>', 0))
            ->select('goods_received_notes.ulid as id', 'goods_received_notes.number', 'suppliers.name as supplier', 'goods_received_notes.received_date', 'products.part_number', 'goods_received_note_lines.quantity_rejected', 'goods_received_note_lines.quantity_damaged', 'goods_received_note_lines.inspection_notes', 'goods_received_note_lines.rejection_disposition');
        $this->common($q, $request, 'goods_received_notes', 'received_date');

        return $this->page($request, $q, [], true, 'goods_received_note_lines.id');
    }

    /** Supplier credit notes. */
    public function creditNotes(Request $request): JsonResponse
    {
        $this->financials($request);
        $q = DB::table('supplier_credit_notes')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_credit_notes.supplier_id')
            ->where('supplier_credit_notes.organization_id', $this->org($request))
            ->select('supplier_credit_notes.ulid as id', 'supplier_credit_notes.number', 'supplier_credit_notes.credit_note_number', 'suppliers.name as supplier', 'supplier_credit_notes.reason_type', 'supplier_credit_notes.credit_date', 'supplier_credit_notes.status', 'supplier_credit_notes.currency_code', 'supplier_credit_notes.total');
        $this->common($q, $request, 'supplier_credit_notes', 'credit_date');

        return $this->page($request, $q, ['total'], true, 'supplier_credit_notes.id');
    }

    /** Purchase orders per month (count and value, excluding drafts and rejected/cancelled). */
    public function monthlyPurchases(Request $request): JsonResponse
    {
        $q = DB::table('purchase_orders')
            ->where('organization_id', $this->org($request))
            ->whereNotIn('status', ['draft', 'pending_approval', 'rejected', 'cancelled'])
            ->whereIn('warehouse_id', InventoryScope::warehouseIds($request->user())->toBase())
            ->groupByRaw("DATE_FORMAT(order_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(order_date, '%Y-%m') as month")->selectRaw('COUNT(*) as order_count')->selectRaw('SUM(total) as total');
        $this->dates($q, $request, 'order_date');

        return $this->grouped($request, $q, ['total'], $this->costs($request), 'month');
    }

    /** Counts for the purchasing home page (no money unless permitted). */
    public function dashboard(Request $request): JsonResponse
    {
        $org = $this->org($request);
        $count = fn (string $table, array $statuses) => DB::table($table)->where('organization_id', $org)->whereIn('status', $statuses)->count();
        $data = [
            'orders_pending_approval' => $count('purchase_orders', ['pending_approval']),
            'orders_open' => $count('purchase_orders', ['approved', 'partially_received']),
            'receipts_awaiting_posting' => $count('goods_received_notes', ['submitted', 'approved']),
            'invoices_pending_approval' => $count('supplier_invoices', ['pending_approval']),
            'payments_awaiting_posting' => $count('supplier_payments', ['draft', 'approved']),
            'credit_notes_pending_approval' => $count('supplier_credit_notes', ['pending_approval']),
        ];
        if ($request->user()->can(P::REPORTS_VIEW_FINANCIALS)) {
            $data['overdue_invoices'] = DB::table('supplier_invoices')->where('organization_id', $org)->whereIn('status', ['posted', 'partially_paid'])->whereRaw('due_date < CURDATE()')->count();
            $data['uncleared_cheques'] = DB::table('supplier_payments')->where('organization_id', $org)->where('method', 'cheque')->whereIn('cheque_status', ['pending', 'deposited'])->count();
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    // --- helpers ------------------------------------------------------------

    private function org(Request $request): int
    {
        return (int) $request->user()->organizationId();
    }

    private function costs(Request $request): bool
    {
        return (bool) $request->user()->can(P::REPORTS_VIEW_COSTS);
    }

    private function financials(Request $request): void
    {
        if (! $request->user()->can(P::REPORTS_VIEW_FINANCIALS)) {
            throw new AuthorizationException('This report needs permission to view purchasing financials.');
        }
    }

    private function orderQuery(Request $request): Builder
    {
        $q = DB::table('purchase_orders')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->where('purchase_orders.organization_id', $this->org($request))
            ->whereIn('purchase_orders.warehouse_id', InventoryScope::warehouseIds($request->user())->toBase());
        if ($s = $request->input('filter.supplier_id')) {
            $q->where('suppliers.ulid', $s);
        }

        return $q;
    }

    private function invoiceQuery(Request $request): Builder
    {
        $this->financials($request);
        $q = DB::table('supplier_invoices')
            ->join('suppliers', 'suppliers.id', '=', 'supplier_invoices.supplier_id')
            ->where('supplier_invoices.organization_id', $this->org($request))
            ->select('supplier_invoices.ulid as id', 'supplier_invoices.internal_reference', 'supplier_invoices.invoice_number', 'suppliers.name as supplier', 'supplier_invoices.invoice_date', 'supplier_invoices.due_date', 'supplier_invoices.status', 'supplier_invoices.match_status', 'supplier_invoices.currency_code', 'supplier_invoices.total', 'supplier_invoices.amount_settled')
            ->selectRaw('(supplier_invoices.total - supplier_invoices.amount_settled) as outstanding');
        if ($s = $request->input('filter.supplier_id')) {
            $q->where('suppliers.ulid', $s);
        }

        return $q;
    }

    private function common(Builder $q, Request $request, string $table, string $dateColumn): void
    {
        if ($s = $request->input('filter.supplier_id')) {
            $q->where('suppliers.ulid', $s);
        }
        $this->dates($q, $request, "{$table}.{$dateColumn}");
        $this->status($q, $request, "{$table}.status");
    }

    private function dates(Builder $q, Request $request, string $column): void
    {
        $request->validate(['filter.date_from' => ['nullable', 'date_format:Y-m-d'], 'filter.date_to' => ['nullable', 'date_format:Y-m-d']]);
        if ($f = $request->input('filter.date_from')) {
            $q->where($column, '>=', $f);
        }
        if ($t = $request->input('filter.date_to')) {
            $q->where($column, '<=', $t);
        }
    }

    private function status(Builder $q, Request $request, string $column): void
    {
        if ($s = $request->input('filter.status')) {
            $q->where($column, $s);
        }
    }

    /**
     * @param  list<string>  $totals  money columns summed over every matching row
     */
    private function page(Request $request, Builder $q, array $totals, bool $showMoney, string $key): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));
        $sums = [];
        foreach ($totals as $column) {
            $sums[$column] = $showMoney ? $this->sum($q, $column) : null;
        }
        $rows = (clone $q)->orderByDesc($key)->paginate($perPage)->withQueryString();
        $items = collect($rows->items())->map(function (object $row) use ($totals, $showMoney) {
            $row = (array) $row;
            if (! $showMoney) {
                foreach (array_merge($totals, ['unit_price']) as $c) {
                    unset($row[$c]);
                }
            }

            return $row;
        })->all();

        return response()->json(['success' => true, 'data' => $items, 'meta' => ['pagination' => $this->pagination($rows), 'totals' => $sums]]);
    }

    /**
     * @param  list<string>  $totals
     */
    private function grouped(Request $request, Builder $q, array $totals, bool $showMoney = true, string $orderBy = 'supplier'): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));
        $rows = (clone $q)->orderBy($orderBy)->paginate($perPage)->withQueryString();
        $items = collect($rows->items())->map(function (object $row) use ($totals, $showMoney) {
            $row = (array) $row;
            if (! $showMoney) {
                foreach ($totals as $c) {
                    unset($row[$c]);
                }
            }

            return $row;
        })->all();
        $sums = [];
        foreach ($totals as $c) {
            $sums[$c] = $showMoney ? (string) collect($rows->items())->reduce(fn (BigDecimal $sum, $r) => $sum->plus((string) $r->{$c}), BigDecimal::zero())->toScale(4, RoundingMode::HalfUp) : null;
        }

        return response()->json(['success' => true, 'data' => $items, 'meta' => ['pagination' => $this->pagination($rows), 'totals' => $sums]]);
    }

    /**
     * @param  LengthAwarePaginator<int, object>  $rows
     * @return array<string, int|null>
     */
    private function pagination(LengthAwarePaginator $rows): array
    {
        return ['current_page' => $rows->currentPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(), 'last_page' => $rows->lastPage(), 'from' => $rows->firstItem(), 'to' => $rows->lastItem()];
    }

    private function sum(Builder $q, string $column): string
    {
        $total = DB::query()->fromSub(clone $q, 't')->selectRaw("COALESCE(SUM(`{$column}`), 0) as s")->value('s');

        return (string) BigDecimal::of((string) $total)->toScale(4, RoundingMode::HalfUp);
    }
}
