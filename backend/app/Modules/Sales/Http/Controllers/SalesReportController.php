<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Sales\Services\SalesScope;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales reports. Every report is calculated from the document tables (never from
 * stored balances), scoped to the user's organisation, warehouses and customers
 * (a representative sees only their own documents), paginated, and carries
 * meta.totals over every matching row. Money columns are removed unless the user
 * holds sales_reports.view_financials. No report shows receivables, payments or
 * outstanding balances: those belong to Stage 2.8.
 *
 * Common filters: customer_id, representative_id, warehouse_id, status, date_from, date_to.
 */
class SalesReportController extends Controller
{
    /** Order statuses still waiting for fulfilment. */
    private const OPEN = ['approved', 'partially_reserved', 'reserved', 'picking', 'partially_dispatched', 'dispatched', 'partially_invoiced'];

    /** @var list<string> money-looking columns removed without view_financials */
    private const MONEY = ['subtotal', 'tax_total', 'total', 'unit_price', 'list_price', 'line_total', 'value', 'revenue', 'average_order_value', 'discount_amount', 'unit_cost', 'total_cost', 'undispatched_value', 'uninvoiced_value', 'credit_limit'];

    // --- quotations ---------------------------------------------------------

    public function quotations(Request $request): JsonResponse
    {
        $q = $this->scoped($request, DB::table('sales_quotations'), 'sales_quotations')
            ->join('customers', 'customers.id', '=', 'sales_quotations.customer_id')
            ->select('sales_quotations.ulid as id', 'sales_quotations.number', 'customers.shop_name as customer', 'sales_quotations.quotation_date', 'sales_quotations.valid_until', 'sales_quotations.status', 'sales_quotations.currency_code', 'sales_quotations.total');
        $this->filters($q, $request, 'sales_quotations', 'quotation_date');

        return $this->page($request, $q, ['total'], 'sales_quotations.id');
    }

    /** Quotations per status with the value and how many became orders. */
    public function quotationConversion(Request $request): JsonResponse
    {
        $q = $this->scoped($request, DB::table('sales_quotations'), 'sales_quotations')
            ->leftJoin('sales_orders', 'sales_orders.quotation_id', '=', 'sales_quotations.id')
            ->groupBy('sales_quotations.status')
            ->select('sales_quotations.status')
            ->selectRaw('COUNT(DISTINCT sales_quotations.id) as quotations')
            ->selectRaw('COUNT(DISTINCT sales_orders.id) as converted_to_orders')
            ->selectRaw('SUM(sales_quotations.total) as value');
        $this->filters($q, $request, 'sales_quotations', 'quotation_date');

        return $this->grouped($request, $q, ['value'], 'status');
    }

    // --- orders -------------------------------------------------------------

    public function orders(Request $request): JsonResponse
    {
        $q = $this->orderQuery($request)
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'sales_orders.sales_channel', 'sales_orders.payment_terms', 'sales_orders.order_date', 'sales_orders.status', 'sales_orders.currency_code', 'sales_orders.total');
        $this->filters($q, $request, 'sales_orders', 'order_date');

        return $this->page($request, $q, ['total'], 'sales_orders.id');
    }

    public function pendingApproval(Request $request): JsonResponse
    {
        $q = $this->orderQuery($request)->where('sales_orders.status', 'submitted')
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'sales_orders.order_date', 'sales_orders.submitted_at', 'sales_orders.currency_code', 'sales_orders.total')
            ->selectRaw('DATEDIFF(CURDATE(), DATE(sales_orders.submitted_at)) as days_waiting');
        $this->filters($q, $request, 'sales_orders', 'order_date', false);

        return $this->page($request, $q, ['total'], 'sales_orders.id');
    }

    /** Order lines still waiting to be dispatched. */
    public function openOrders(Request $request): JsonResponse
    {
        $q = $this->lineQuery($request)
            ->whereIn('sales_orders.status', self::OPEN)
            ->whereColumn('sales_order_items.quantity_dispatched', '<', 'sales_order_items.quantity_approved')
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'sales_orders.required_date', 'sales_order_items.part_number', 'sales_order_items.quantity_approved', 'sales_order_items.quantity_reserved', 'sales_order_items.quantity_dispatched')
            ->selectRaw('(sales_order_items.quantity_approved - sales_order_items.quantity_dispatched) as quantity_outstanding')
            ->selectRaw('(sales_orders.required_date IS NOT NULL AND sales_orders.required_date < CURDATE()) as is_late');
        $this->filters($q, $request, 'sales_orders', 'order_date', false);

        return $this->page($request, $q, [], 'sales_order_items.id');
    }

    /** Approved quantity with no stock reserved: shortages and backorders. */
    public function backorders(Request $request): JsonResponse
    {
        $q = $this->lineQuery($request)
            ->whereIn('sales_orders.status', self::OPEN)
            ->whereRaw('sales_order_items.quantity_reserved + sales_order_items.quantity_dispatched < sales_order_items.quantity_approved')
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'sales_order_items.part_number', 'sales_order_items.quantity_approved', 'sales_order_items.quantity_reserved', 'sales_order_items.quantity_dispatched')
            ->selectRaw('(sales_order_items.quantity_approved - sales_order_items.quantity_reserved - sales_order_items.quantity_dispatched) as quantity_unreserved');
        $this->filters($q, $request, 'sales_orders', 'order_date', false);

        return $this->page($request, $q, [], 'sales_order_items.id');
    }

    /** Stock currently held for orders, by order line. */
    public function reservations(Request $request): JsonResponse
    {
        $q = $this->lineQuery($request)
            ->where('sales_order_items.quantity_reserved', '>', 0)
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'sales_order_items.part_number', 'sales_order_items.quantity_reserved', 'sales_orders.status');
        $this->filters($q, $request, 'sales_orders', 'order_date', false);

        return $this->page($request, $q, [], 'sales_order_items.id');
    }

    // --- picking, dispatch --------------------------------------------------

    public function picking(Request $request): JsonResponse
    {
        $q = $this->scoped($request, DB::table('sales_picks'), 'sales_picks')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_picks.sales_order_id')
            ->join('customers', 'customers.id', '=', 'sales_orders.customer_id')
            ->select('sales_picks.ulid as id', 'sales_picks.number', 'sales_orders.number as order_number', 'customers.shop_name as customer', 'sales_picks.status', 'sales_picks.picked_at')
            ->selectRaw('(SELECT COALESCE(SUM(quantity_to_pick), 0) FROM sales_pick_items WHERE sales_pick_items.sales_pick_id = sales_picks.id) as quantity_to_pick')
            ->selectRaw('(SELECT COALESCE(SUM(quantity_picked), 0) FROM sales_pick_items WHERE sales_pick_items.sales_pick_id = sales_picks.id) as quantity_picked')
            ->selectRaw('(SELECT COALESCE(SUM(quantity_short), 0) FROM sales_pick_items WHERE sales_pick_items.sales_pick_id = sales_picks.id) as quantity_short');
        $this->filters($q, $request, 'sales_picks', 'created_at', false);

        return $this->page($request, $q, [], 'sales_picks.id');
    }

    public function dispatches(Request $request): JsonResponse
    {
        $q = $this->scoped($request, DB::table('sales_dispatches'), 'sales_dispatches')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_dispatches.sales_order_id')
            ->join('customers', 'customers.id', '=', 'sales_dispatches.customer_id')
            ->select('sales_dispatches.ulid as id', 'sales_dispatches.number', 'sales_orders.number as order_number', 'customers.shop_name as customer', 'sales_dispatches.dispatch_date', 'sales_dispatches.vehicle_number', 'sales_dispatches.driver_name', 'sales_dispatches.status')
            ->selectRaw('(SELECT COALESCE(SUM(quantity), 0) FROM sales_dispatch_items WHERE sales_dispatch_items.sales_dispatch_id = sales_dispatches.id) as quantity');
        $this->filters($q, $request, 'sales_dispatches', 'dispatch_date');

        return $this->page($request, $q, [], 'sales_dispatches.id');
    }

    /** Posted dispatch quantity not yet invoiced (net of cancelled invoices). */
    public function dispatchedNotInvoiced(Request $request): JsonResponse
    {
        $q = $this->scoped($request, DB::table('sales_dispatch_items'), 'sales_dispatches', joinDispatch: true)
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_dispatches.sales_order_id')
            ->join('customers', 'customers.id', '=', 'sales_dispatches.customer_id')
            ->join('sales_order_items', 'sales_order_items.id', '=', 'sales_dispatch_items.sales_order_item_id')
            ->where('sales_dispatches.status', 'posted')
            ->whereColumn('sales_dispatch_items.quantity_invoiced', '<', 'sales_dispatch_items.quantity')
            ->select('sales_dispatches.ulid as id', 'sales_dispatches.number', 'sales_orders.number as order_number', 'customers.shop_name as customer', 'sales_dispatches.dispatch_date', 'sales_order_items.part_number', 'sales_dispatch_items.quantity', 'sales_dispatch_items.quantity_invoiced')
            ->selectRaw('(sales_dispatch_items.quantity - sales_dispatch_items.quantity_invoiced) as quantity_uninvoiced')
            ->selectRaw('((sales_dispatch_items.quantity - sales_dispatch_items.quantity_invoiced) * sales_order_items.unit_price) as uninvoiced_value');
        $this->filters($q, $request, 'sales_dispatches', 'dispatch_date', false);

        return $this->page($request, $q, ['uninvoiced_value'], 'sales_dispatch_items.id');
    }

    // --- invoices and sales analysis ---------------------------------------

    public function invoices(Request $request): JsonResponse
    {
        $q = $this->scoped($request, DB::table('sales_invoices'), 'sales_invoices')
            ->join('customers', 'customers.id', '=', 'sales_invoices.customer_id')
            ->select('sales_invoices.ulid as id', 'sales_invoices.number', 'customers.shop_name as customer', 'sales_invoices.invoice_date', 'sales_invoices.due_date', 'sales_invoices.status', 'sales_invoices.financial_posting_status', 'sales_invoices.currency_code', 'sales_invoices.total');
        $this->filters($q, $request, 'sales_invoices', 'invoice_date');

        return $this->page($request, $q, ['total'], 'sales_invoices.id');
    }

    public function byCustomer(Request $request): JsonResponse
    {
        $q = $this->invoiceGroup($request)->join('customers', 'customers.id', '=', 'sales_invoices.customer_id')
            ->groupBy('customers.id', 'customers.code', 'customers.shop_name', 'sales_invoices.currency_code')
            ->select('customers.code as customer_code', 'customers.shop_name as customer', 'sales_invoices.currency_code');

        return $this->analysis($request, $q, 'customer');
    }

    public function byRepresentative(Request $request): JsonResponse
    {
        $q = $this->invoiceGroup($request)->leftJoin('sales_representatives', 'sales_representatives.id', '=', 'sales_invoices.sales_representative_id')
            ->groupBy('sales_representatives.id', 'sales_representatives.name', 'sales_invoices.currency_code')
            ->selectRaw("COALESCE(sales_representatives.name, 'No representative') as representative")->addSelect('sales_invoices.currency_code');

        return $this->analysis($request, $q, 'representative');
    }

    public function byChannel(Request $request): JsonResponse
    {
        $q = $this->invoiceGroup($request)->join('sales_orders', 'sales_orders.id', '=', 'sales_invoices.sales_order_id')
            ->groupBy('sales_orders.sales_channel', 'sales_orders.payment_terms', 'sales_invoices.currency_code')
            ->select('sales_orders.sales_channel', 'sales_orders.payment_terms', 'sales_invoices.currency_code');

        return $this->analysis($request, $q, 'sales_channel');
    }

    public function byProduct(Request $request): JsonResponse
    {
        $q = $this->invoiceGroup($request, lines: true)
            ->groupBy('sales_invoice_items.part_number', 'sales_invoices.currency_code')
            ->select('sales_invoice_items.part_number', 'sales_invoices.currency_code')
            ->selectRaw('SUM(sales_invoice_items.quantity) as quantity')
            ->selectRaw('SUM(sales_invoice_items.line_total) as revenue');

        return $this->grouped($request, $q, ['revenue'], 'part_number');
    }

    public function monthly(Request $request): JsonResponse
    {
        $q = $this->invoiceGroup($request)
            ->groupByRaw("DATE_FORMAT(sales_invoices.invoice_date, '%Y-%m')")->groupBy('sales_invoices.currency_code')
            ->selectRaw("DATE_FORMAT(sales_invoices.invoice_date, '%Y-%m') as month")->addSelect('sales_invoices.currency_code');

        return $this->analysis($request, $q, 'month');
    }

    // --- control reports ----------------------------------------------------

    /** Lines sold at a manually overridden price, with the reason. */
    public function priceOverrides(Request $request): JsonResponse
    {
        $q = $this->lineQuery($request)->whereNotNull('sales_order_items.override_reason')
            ->leftJoin('users', 'users.id', '=', 'sales_order_items.override_by')
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'sales_order_items.part_number', 'sales_order_items.list_price', 'sales_order_items.unit_price', 'sales_order_items.override_reason', 'users.name as overridden_by')
            ->selectRaw('(sales_order_items.unit_price - sales_order_items.list_price) as price_difference');
        $this->filters($q, $request, 'sales_orders', 'order_date', false);

        return $this->page($request, $q, [], 'sales_order_items.id');
    }

    /** Orders approved past the customer credit limit by an authorised override. */
    public function creditOverrides(Request $request): JsonResponse
    {
        $q = $this->orderQuery($request)->whereNotNull('sales_orders.credit_override_reason')
            ->leftJoin('users', 'users.id', '=', 'sales_orders.credit_override_by')
            ->select('sales_orders.ulid as id', 'sales_orders.number', 'customers.shop_name as customer', 'customers.credit_limit', 'sales_orders.total', 'sales_orders.credit_override_reason', 'users.name as overridden_by');
        $this->filters($q, $request, 'sales_orders', 'order_date', false);

        return $this->page($request, $q, ['total'], 'sales_orders.id');
    }

    /** Counts of work waiting for someone. No money. */
    public function dashboard(Request $request): JsonResponse
    {
        $orders = fn () => $this->orderQuery($request);
        $data = [
            'quotations_pending_approval' => $this->scoped($request, DB::table('sales_quotations'), 'sales_quotations')->where('status', 'submitted')->count(),
            'quotations_awaiting_customer' => $this->scoped($request, DB::table('sales_quotations'), 'sales_quotations')->where('status', 'sent')->count(),
            'orders_pending_approval' => $orders()->where('sales_orders.status', 'submitted')->count(),
            'orders_ready_to_reserve' => $orders()->whereIn('sales_orders.status', ['approved', 'partially_reserved'])->count(),
            'orders_to_pick' => $orders()->whereIn('sales_orders.status', ['reserved', 'picking', 'partially_dispatched'])->count(),
            'orders_late' => $orders()->whereIn('sales_orders.status', self::OPEN)->whereNotNull('sales_orders.required_date')->whereRaw('sales_orders.required_date < CURDATE()')->count(),
            'dispatches_draft' => $this->scoped($request, DB::table('sales_dispatches'), 'sales_dispatches')->where('status', 'draft')->count(),
            'invoices_draft' => $this->scoped($request, DB::table('sales_invoices'), 'sales_invoices')->where('status', 'draft')->count(),
            'invoices_awaiting_receivables' => $this->scoped($request, DB::table('sales_invoices'), 'sales_invoices')->where('status', 'issued')->where('financial_posting_status', 'pending_ar_integration')->count(),
        ];

        return response()->json(['success' => true, 'data' => $data]);
    }

    // --- helpers ------------------------------------------------------------

    private function financials(Request $request): bool
    {
        return (bool) $request->user()->can(P::REPORTS_VIEW_FINANCIALS);
    }

    /**
     * Organisation, representative and warehouse scope for a document table.
     * $joinDispatch scopes a dispatch-item query through its dispatch header.
     */
    private function scoped(Request $request, Builder $q, string $table, bool $joinDispatch = false): Builder
    {
        $user = $request->user();
        if ($joinDispatch) {
            $q->join('sales_dispatches', 'sales_dispatches.id', '=', 'sales_dispatch_items.sales_dispatch_id');
        }
        $q->where("{$table}.organization_id", $user->organizationId());
        if (Schema::hasColumn($table, 'warehouse_id')) {
            $q->whereIn("{$table}.warehouse_id", InventoryScope::warehouseIds($user)->toBase());
        }
        if (! SalesScope::seesAll($user)) {
            $reps = SalesScope::representativeIds($user);
            $q->where(function (Builder $w) use ($table, $reps, $user): void {
                $w->where("{$table}.created_by", $user->getAuthIdentifier());
                if ($reps !== []) {
                    $w->orWhereIn("{$table}.sales_representative_id", $reps);
                }
            });
        }

        return $q;
    }

    private function orderQuery(Request $request): Builder
    {
        return $this->scoped($request, DB::table('sales_orders'), 'sales_orders')->join('customers', 'customers.id', '=', 'sales_orders.customer_id');
    }

    private function lineQuery(Request $request): Builder
    {
        return $this->orderQuery($request)->join('sales_order_items', 'sales_order_items.sales_order_id', '=', 'sales_orders.id');
    }

    /** Issued invoices (not draft or cancelled) with optional line join, grouped by the caller. */
    private function invoiceGroup(Request $request, bool $lines = false): Builder
    {
        $q = $this->scoped($request, DB::table('sales_invoices'), 'sales_invoices')->where('sales_invoices.status', 'issued');
        if ($lines) {
            $q->join('sales_invoice_items', 'sales_invoice_items.sales_invoice_id', '=', 'sales_invoices.id');
        }
        $this->filters($q, $request, 'sales_invoices', 'invoice_date', false);

        return $q;
    }

    private function analysis(Request $request, Builder $q, string $order): JsonResponse
    {
        $q->selectRaw('COUNT(*) as invoices')->selectRaw('SUM(sales_invoices.subtotal) as subtotal')->selectRaw('SUM(sales_invoices.total) as revenue');

        return $this->grouped($request, $q, ['revenue', 'subtotal'], $order);
    }

    private function filters(Builder $q, Request $request, string $table, string $dateColumn, bool $status = true): void
    {
        $request->validate(['filter.date_from' => ['nullable', 'date_format:Y-m-d'], 'filter.date_to' => ['nullable', 'date_format:Y-m-d']]);
        if ($f = $request->input('filter.date_from')) {
            $q->where("{$table}.{$dateColumn}", '>=', $f);
        }
        if ($t = $request->input('filter.date_to')) {
            $q->where("{$table}.{$dateColumn}", '<=', $t);
        }
        if ($status && ($s = $request->input('filter.status'))) {
            $q->where("{$table}.status", $s);
        }
        if (($c = $request->input('filter.customer_id')) && $this->hasCustomer($table)) {
            $q->whereIn("{$table}.customer_id", DB::table('customers')->where('ulid', $c)->select('id'));
        }
        if (($w = $request->input('filter.warehouse_id')) && Schema::hasColumn($table, 'warehouse_id')) {
            $q->whereIn("{$table}.warehouse_id", DB::table('warehouses')->where('ulid', $w)->select('id'));
        }
        if (($r = $request->input('filter.representative_id')) && Schema::hasColumn($table, 'sales_representative_id')) {
            $q->whereIn("{$table}.sales_representative_id", DB::table('sales_representatives')->where('ulid', $r)->select('id'));
        }
    }

    private function hasCustomer(string $table): bool
    {
        return Schema::hasColumn($table, 'customer_id');
    }

    /** @param  list<string>  $totals  money columns summed over every matching row */
    private function page(Request $request, Builder $q, array $totals, string $key): JsonResponse
    {
        $show = $this->financials($request);
        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));
        $sums = [];
        foreach ($totals as $column) {
            $sums[$column] = $show ? $this->sum($q, $column) : null;
        }
        $rows = (clone $q)->orderByDesc($key)->paginate($perPage)->withQueryString();

        return $this->respond($rows, $show, $sums);
    }

    /** @param  list<string>  $totals */
    private function grouped(Request $request, Builder $q, array $totals, string $orderBy): JsonResponse
    {
        $show = $this->financials($request);
        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));
        $sums = [];
        foreach ($totals as $c) {
            $sums[$c] = $show ? $this->sum($q, $c) : null;
        }
        $rows = (clone $q)->orderBy($orderBy)->paginate($perPage)->withQueryString();

        return $this->respond($rows, $show, $sums);
    }

    /**
     * @param  LengthAwarePaginator<int, object>  $rows
     * @param  array<string, string|null>  $sums
     */
    private function respond($rows, bool $show, array $sums): JsonResponse
    {
        $items = collect($rows->items())->map(function (object $row) use ($show) {
            $row = (array) $row;
            if (! $show) {
                foreach (self::MONEY as $c) {
                    unset($row[$c]);
                }
            }

            return $row;
        })->all();

        return response()->json(['success' => true, 'data' => $items, 'meta' => [
            'pagination' => ['current_page' => $rows->currentPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(), 'last_page' => $rows->lastPage(), 'from' => $rows->firstItem(), 'to' => $rows->lastItem()],
            'totals' => $sums,
        ]]);
    }

    private function sum(Builder $q, string $column): string
    {
        $total = DB::query()->fromSub(clone $q, 't')->selectRaw("COALESCE(SUM(`{$column}`), 0) as s")->value('s');

        return (string) BigDecimal::of((string) $total)->toScale(4, RoundingMode::HalfUp);
    }
}
