<?php

namespace App\Modules\CustomerReturns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\Inventory\Services\InventoryScope;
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
 * Customer return reports. Each is calculated from the return documents and the stock ledger
 * tables (never from a stored summary), scoped to the user's organisation, warehouses and
 * customers, paginated, and carries meta.totals over every matching row. Money columns are removed
 * unless the user holds customer_return_reports.view_financials. No report shows receivables,
 * refunds or settlements: those belong to Stage 2.8.
 *
 * Common filters: customer_id, warehouse_id, status, date_from, date_to (return date).
 */
class CustomerReturnReportController extends Controller
{
    /** @var list<string> money-looking columns removed without view_financials */
    private const MONEY = ['total', 'subtotal', 'value', 'credit_value', 'restock_value', 'unit_price', 'unit_cost', 'total_value', 'uncredited_value', 'returned_value'];

    // --- the return workflow ------------------------------------------------

    public function returns(Request $request): JsonResponse
    {
        $q = $this->returnQuery($request)
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'customers.shop_name as customer', 'sales_invoices.number as invoice_number', 'customer_returns.return_date', 'customer_returns.status')
            ->selectRaw('(SELECT COALESCE(SUM(quantity_requested), 0) FROM customer_return_items WHERE customer_return_id = customer_returns.id) as quantity_requested')
            ->selectRaw('(SELECT COALESCE(SUM(quantity_received), 0) FROM customer_return_items WHERE customer_return_id = customer_returns.id) as quantity_received');
        $this->filters($q, $request);

        return $this->page($request, $q, [], 'customer_returns.id');
    }

    public function pendingApproval(Request $request): JsonResponse
    {
        return $this->byStatus($request, 'submitted', 'submitted_at');
    }

    public function awaitingReceipt(Request $request): JsonResponse
    {
        return $this->byStatus($request, 'approved', 'approved_at');
    }

    public function awaitingInspection(Request $request): JsonResponse
    {
        return $this->byStatus($request, 'received', 'received_at');
    }

    public function awaitingDisposal(Request $request): JsonResponse
    {
        return $this->byStatus($request, 'inspected', 'inspected_at');
    }

    // --- analysis -----------------------------------------------------------

    public function byReason(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->join('customer_return_reasons', 'customer_return_reasons.id', '=', 'customer_return_items.reason_id')
            ->groupBy('customer_return_reasons.id', 'customer_return_reasons.name')
            ->select('customer_return_reasons.name as reason')
            ->selectRaw('COUNT(DISTINCT customer_returns.id) as returns')
            ->selectRaw('SUM(customer_return_items.quantity_requested) as quantity_requested')
            ->selectRaw('SUM(customer_return_items.quantity_received) as quantity_received')
            ->selectRaw('SUM(customer_return_items.quantity_rejected) as quantity_rejected');
        $this->filters($q, $request);

        return $this->grouped($request, $q, [], 'reason');
    }

    public function byCustomer(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->groupBy('customers.id', 'customers.code', 'customers.shop_name')
            ->select('customers.code as customer_code', 'customers.shop_name as customer')
            ->selectRaw('COUNT(DISTINCT customer_returns.id) as returns')
            ->selectRaw('SUM(customer_return_items.quantity_received) as quantity_received')
            ->selectRaw('SUM(customer_return_items.quantity_received * customer_return_items.unit_price) as returned_value');
        $this->filters($q, $request);

        return $this->grouped($request, $q, ['returned_value'], 'customer');
    }

    public function byProduct(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->groupBy('customer_return_items.part_number')
            ->select('customer_return_items.part_number')
            ->selectRaw('COUNT(DISTINCT customer_returns.id) as returns')
            ->selectRaw('SUM(customer_return_items.quantity_received) as quantity_received')
            ->selectRaw('SUM(customer_return_items.quantity_rejected) as quantity_rejected')
            ->selectRaw('SUM(customer_return_items.quantity_received * customer_return_items.unit_price) as returned_value');
        $this->filters($q, $request);

        return $this->grouped($request, $q, ['returned_value'], 'part_number');
    }

    public function monthly(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->groupByRaw("DATE_FORMAT(customer_returns.return_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(customer_returns.return_date, '%Y-%m') as month")
            ->selectRaw('COUNT(DISTINCT customer_returns.id) as returns')
            ->selectRaw('SUM(customer_return_items.quantity_received) as quantity_received')
            ->selectRaw('SUM(customer_return_items.quantity_received * customer_return_items.unit_price) as returned_value');
        $this->filters($q, $request);

        return $this->grouped($request, $q, ['returned_value'], 'month');
    }

    /** Returned goods the inspection did not accept, with the inspector's note. */
    public function rejectedGoods(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->where('customer_return_items.quantity_rejected', '>', 0)
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'customers.shop_name as customer', 'customer_return_items.part_number', 'customer_return_items.quantity_received', 'customer_return_items.quantity_rejected', 'customer_return_items.inspection_notes');
        $this->filters($q, $request);

        return $this->page($request, $q, [], 'customer_return_items.id');
    }

    /** Accepted goods by what happened to them (posted dispositions only). */
    public function dispositions(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->join('customer_return_dispositions', 'customer_return_dispositions.customer_return_item_id', '=', 'customer_return_items.id')
            ->whereNotNull('customer_return_dispositions.stock_movement_id')
            ->groupBy('customer_return_dispositions.disposition')
            ->select('customer_return_dispositions.disposition')
            ->selectRaw('COUNT(*) as line_count')
            ->selectRaw('SUM(customer_return_dispositions.quantity) as quantity')
            ->selectRaw('SUM(customer_return_dispositions.total_value) as value');
        $this->filters($q, $request);

        return $this->grouped($request, $q, ['value'], 'disposition');
    }

    /** Goods put back into saleable stock, at their original dispatch cost. */
    public function restocked(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->join('customer_return_dispositions', 'customer_return_dispositions.customer_return_item_id', '=', 'customer_return_items.id')
            ->where('customer_return_dispositions.disposition', 'restock')->whereNotNull('customer_return_dispositions.stock_movement_id')
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'customer_return_items.part_number', 'customer_return_dispositions.quantity', 'customer_return_dispositions.unit_cost', 'customer_return_dispositions.total_value');
        $this->filters($q, $request);

        return $this->page($request, $q, ['total_value'], 'customer_return_dispositions.id');
    }

    /** Stock held in locations that are not saleable (quarantine, damaged, scrap awaiting write-off), as it is now. */
    public function quarantineStock(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = DB::table('stock_balances')
            ->join('warehouse_locations', 'warehouse_locations.id', '=', 'stock_balances.warehouse_location_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_balances.warehouse_id')
            ->join('products', 'products.id', '=', 'stock_balances.product_id')
            ->where('stock_balances.organization_id', $user->organizationId())
            ->whereIn('stock_balances.warehouse_id', InventoryScope::warehouseIds($user)->toBase())
            ->where('warehouse_locations.is_saleable', false)->where('stock_balances.quantity_on_hand', '>', 0)
            ->select('stock_balances.id as id', 'warehouses.name as warehouse', 'warehouse_locations.code as location', 'products.part_number', 'stock_balances.quantity_on_hand');

        return $this->page($request, $q, [], 'stock_balances.id');
    }

    /** Scrapped goods and the draft stock adjustment that must be approved to write them off. */
    public function scrapWriteOffs(Request $request): JsonResponse
    {
        $q = $this->returnQuery($request)->join('stock_adjustments', 'stock_adjustments.id', '=', 'customer_returns.stock_adjustment_id')
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'stock_adjustments.number as adjustment_number', 'stock_adjustments.status as adjustment_status')
            ->selectRaw("(SELECT COALESCE(SUM(d.quantity), 0) FROM customer_return_dispositions d JOIN customer_return_items i ON i.id = d.customer_return_item_id WHERE i.customer_return_id = customer_returns.id AND d.disposition = 'scrap') as quantity_scrapped");
        $this->filters($q, $request);

        return $this->page($request, $q, [], 'customer_returns.id');
    }

    // --- credit -------------------------------------------------------------

    public function creditNotes(Request $request): JsonResponse
    {
        $q = $this->creditQuery($request)
            ->select('customer_credit_notes.ulid as id', 'customer_credit_notes.number', 'customers.shop_name as customer', 'customer_returns.number as return_number', 'customer_credit_notes.credit_date', 'customer_credit_notes.status', 'customer_credit_notes.financial_posting_status', 'customer_credit_notes.currency_code', 'customer_credit_notes.total');
        if ($d = $request->input('filter.date_from')) {
            $q->where('customer_credit_notes.credit_date', '>=', $d);
        }
        if ($d = $request->input('filter.date_to')) {
            $q->where('customer_credit_notes.credit_date', '<=', $d);
        }
        if ($s = $request->input('filter.status')) {
            $q->where('customer_credit_notes.status', $s);
        }

        return $this->page($request, $q, ['total'], 'customer_credit_notes.id');
    }

    /** Accepted goods on completed returns that no credit note covers yet. */
    public function uncredited(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->where('customer_returns.status', 'completed')
            ->whereRaw('customer_return_items.quantity_received - customer_return_items.quantity_rejected > customer_return_items.quantity_credited')
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'customers.shop_name as customer', 'customer_return_items.part_number')
            ->selectRaw('(customer_return_items.quantity_received - customer_return_items.quantity_rejected - customer_return_items.quantity_credited) as quantity_uncredited')
            ->selectRaw('((customer_return_items.quantity_received - customer_return_items.quantity_rejected - customer_return_items.quantity_credited) * customer_return_items.unit_price) as uncredited_value');
        $this->filters($q, $request, false);

        return $this->page($request, $q, ['uncredited_value'], 'customer_return_items.id');
    }

    public function warrantyClaims(Request $request): JsonResponse
    {
        $q = $this->itemQuery($request)->where('customer_return_items.warranty_claim', true)
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'customers.shop_name as customer', 'customer_return_items.part_number', 'customer_return_items.quantity_received', 'customer_return_items.supplier_return_reference', 'customer_returns.status');
        $this->filters($q, $request);

        return $this->page($request, $q, [], 'customer_return_items.id');
    }

    /** Returned quantity as a share of invoiced quantity, per product (active returns only). */
    public function returnRate(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = DB::table('sales_invoice_items')
            ->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_items.sales_invoice_id')
            ->where('sales_invoices.organization_id', $user->organizationId())->where('sales_invoices.status', 'issued')
            ->whereIn('sales_invoices.warehouse_id', InventoryScope::warehouseIds($user)->toBase());
        $this->scopeReps($q, $request, 'sales_invoices');
        if ($f = $request->input('filter.date_from')) {
            $q->where('sales_invoices.invoice_date', '>=', $f);
        }
        if ($t = $request->input('filter.date_to')) {
            $q->where('sales_invoices.invoice_date', '<=', $t);
        }
        $q->groupBy('sales_invoice_items.part_number')->select('sales_invoice_items.part_number')
            ->selectRaw('SUM(sales_invoice_items.quantity) as quantity_invoiced')
            ->selectRaw('SUM(sales_invoice_items.quantity_returned) as quantity_returned')
            ->selectRaw('ROUND(100 * SUM(sales_invoice_items.quantity_returned) / SUM(sales_invoice_items.quantity), 2) as return_rate_percent')
            ->havingRaw('SUM(sales_invoice_items.quantity_returned) > 0');

        return $this->grouped($request, $q, [], 'part_number');
    }

    /** Counts of return work waiting for someone. No money. */
    public function dashboard(Request $request): JsonResponse
    {
        $count = fn (string $status): int => $this->returnQuery($request)->where('customer_returns.status', $status)->count();
        $data = [
            'returns_draft' => $count('draft'),
            'returns_pending_approval' => $count('submitted'),
            'returns_awaiting_receipt' => $count('approved'),
            'returns_awaiting_inspection' => $count('received'),
            'returns_awaiting_disposal' => $count('inspected'),
            'returns_uncredited' => $this->itemQuery($request)->where('customer_returns.status', 'completed')
                ->whereRaw('customer_return_items.quantity_received - customer_return_items.quantity_rejected > customer_return_items.quantity_credited')->distinct()->count('customer_returns.id'),
            'credit_notes_draft' => $this->creditQuery($request)->where('customer_credit_notes.status', 'draft')->count(),
            'credit_notes_awaiting_receivables' => $this->creditQuery($request)->where('customer_credit_notes.status', 'issued')->where('customer_credit_notes.financial_posting_status', 'pending_ar_integration')->count(),
        ];

        return response()->json(['success' => true, 'data' => $data]);
    }

    // --- helpers ------------------------------------------------------------

    private function byStatus(Request $request, string $status, string $sinceColumn): JsonResponse
    {
        $q = $this->returnQuery($request)->where('customer_returns.status', $status)
            ->select('customer_returns.ulid as id', 'customer_returns.number', 'customers.shop_name as customer', 'sales_invoices.number as invoice_number', 'customer_returns.return_date')
            ->selectRaw("DATEDIFF(CURDATE(), DATE(customer_returns.{$sinceColumn})) as days_waiting");
        $this->filters($q, $request, false);

        return $this->page($request, $q, [], 'customer_returns.id');
    }

    private function returnQuery(Request $request): Builder
    {
        $user = $request->user();
        $q = DB::table('customer_returns')
            ->join('customers', 'customers.id', '=', 'customer_returns.customer_id')
            ->join('sales_invoices', 'sales_invoices.id', '=', 'customer_returns.sales_invoice_id')
            ->where('customer_returns.organization_id', $user->organizationId())
            ->whereIn('customer_returns.warehouse_id', InventoryScope::warehouseIds($user)->toBase());
        $this->scopeReps($q, $request, 'customer_returns');

        return $q;
    }

    private function itemQuery(Request $request): Builder
    {
        return $this->returnQuery($request)->join('customer_return_items', 'customer_return_items.customer_return_id', '=', 'customer_returns.id')
            ->whereNotIn('customer_returns.status', ['rejected', 'cancelled', 'draft']);
    }

    private function creditQuery(Request $request): Builder
    {
        $user = $request->user();
        $q = DB::table('customer_credit_notes')
            ->join('customers', 'customers.id', '=', 'customer_credit_notes.customer_id')
            ->join('customer_returns', 'customer_returns.id', '=', 'customer_credit_notes.customer_return_id')
            ->where('customer_credit_notes.organization_id', $user->organizationId())
            ->whereIn('customer_returns.warehouse_id', InventoryScope::warehouseIds($user)->toBase());
        $this->scopeReps($q, $request, 'customer_credit_notes');

        return $q;
    }

    private function scopeReps(Builder $q, Request $request, string $table): void
    {
        $user = $request->user();
        if (SalesScope::seesAll($user) || ! Schema::hasColumn($table, 'created_by')) {
            return;
        }
        $reps = SalesScope::representativeIds($user);
        $q->where(function (Builder $w) use ($table, $reps, $user): void {
            $w->where("{$table}.created_by", $user->getAuthIdentifier());
            if ($reps !== []) {
                $w->orWhereIn("{$table}.sales_representative_id", $reps);
            }
        });
    }

    private function filters(Builder $q, Request $request, bool $status = true): void
    {
        $request->validate(['filter.date_from' => ['nullable', 'date_format:Y-m-d'], 'filter.date_to' => ['nullable', 'date_format:Y-m-d']]);
        if ($f = $request->input('filter.date_from')) {
            $q->where('customer_returns.return_date', '>=', $f);
        }
        if ($t = $request->input('filter.date_to')) {
            $q->where('customer_returns.return_date', '<=', $t);
        }
        if ($status && ($s = $request->input('filter.status'))) {
            $q->where('customer_returns.status', $s);
        }
        if ($c = $request->input('filter.customer_id')) {
            $q->whereIn('customer_returns.customer_id', DB::table('customers')->where('ulid', $c)->select('id'));
        }
        if ($w = $request->input('filter.warehouse_id')) {
            $q->whereIn('customer_returns.warehouse_id', DB::table('warehouses')->where('ulid', $w)->select('id'));
        }
    }

    private function financials(Request $request): bool
    {
        return (bool) $request->user()->can(P::REPORTS_VIEW_FINANCIALS);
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
    private function respond(LengthAwarePaginator $rows, bool $show, array $sums): JsonResponse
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
