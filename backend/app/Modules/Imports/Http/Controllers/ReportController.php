<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Imports\Enums\CostStatus;
use App\Modules\Imports\Enums\ShipmentStatus;
use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Import reports, calculated from the document tables and scoped to the
 * caller's organisation and branch. Lists are paginated and carry
 * meta.totals over every matching row. Operational reports need
 * import_reports.view; any report that shows money needs
 * import_reports.view_financials (the money columns are not sent without it).
 *
 * Common filters: supplier_id, status, date_from, date_to (the report's own date column).
 * Figures are labelled by their state: charges are estimates or confirmed,
 * calculations are draft / pending_review / approved / posted.
 */
class ReportController extends Controller
{
    /** @var array<string, string> report => handler */
    private const REPORTS = [
        'shipment-register' => 'register',
        'in-transit' => 'inTransit',
        'arrived' => 'arrived',
        'customs-clearance' => 'customsClearance',
        'shipment-items' => 'shipmentItems',
        'cost-summary' => 'costSummary',
        'freight-expenses' => 'freight',
        'customs-expenses' => 'customs',
        'other-charges' => 'otherCharges',
        'exchange-rate-variance' => 'rateVariance',
        'landed-cost' => 'landedCost',
        'product-landed-cost' => 'productLandedCost',
        'costs-by-supplier' => 'costsBySupplier',
        'costs-by-shipment' => 'costsByShipment',
        'costs-by-date' => 'costsByDate',
        'unallocated-charges' => 'unallocated',
        'pending-landed-cost-approvals' => 'pendingApprovals',
        'landed-cost-adjustments' => 'adjustments',
    ];

    public function show(Request $request, string $report): JsonResponse
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        abort_unless($request->user()?->can(P::REPORTS_VIEW), 403);
        $request->validate(['filter.date_from' => ['nullable', 'date_format:Y-m-d'], 'filter.date_to' => ['nullable', 'date_format:Y-m-d']]);

        /** @var array{0: Builder, 1: list<string>, 2: bool, 3: string, 4?: list<string>} $spec */
        $spec = $this->{self::REPORTS[$report]}($request);
        [$query, $sums, $financial, $key] = $spec;
        $moneyColumns = $spec[4] ?? $sums;
        if ($financial && ! $request->user()->can(P::REPORTS_VIEW_FINANCIALS)) {
            throw new AuthorizationException('This report needs permission to view import financials.');
        }
        $showMoney = $financial || $request->user()->can(P::REPORTS_VIEW_FINANCIALS);

        $perPage = max(1, min(100, (int) $request->input('per_page', 25)));
        $totals = [];
        foreach ($sums as $column) {
            $totals[$column] = $showMoney ? (string) ($this->sum($query, $column)) : null;
        }
        $rows = (clone $query)->orderByDesc($key)->paginate($perPage)->withQueryString();
        $items = collect($rows->items())->map(function (object $row) use ($moneyColumns, $showMoney): array {
            $row = (array) $row;
            if (! $showMoney) {
                foreach ($moneyColumns as $column) {
                    unset($row[$column]);
                }
            }

            return $row;
        })->all();

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => ['report' => $report, 'financials_visible' => $showMoney, 'totals' => $totals, 'pagination' => [
                'current_page' => $rows->currentPage(), 'per_page' => $rows->perPage(), 'total' => $rows->total(), 'last_page' => $rows->lastPage(),
            ]],
        ]);
    }

    // --- shipment reports ------------------------------------------------------------------------

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function register(Request $request): array
    {
        $q = $this->shipments($request)->select(
            's.ulid as id', 's.number', 's.name', 'sup.name as supplier', 's.status', 's.shipment_type', 's.origin_country', 's.destination_country',
            's.estimated_arrival_date', 's.actual_arrival_date', 's.customs_clearance_date', 's.bill_of_lading_number', 's.container_number',
        )->selectRaw('(SELECT COUNT(*) FROM import_shipment_items i WHERE i.import_shipment_id = s.id) as item_count');
        $this->dates($q, $request, 's.created_at');

        return [$q, [], false, 's.id'];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function inTransit(Request $request): array
    {
        $q = $this->shipments($request)->whereIn('s.status', [ShipmentStatus::Booked->value, ShipmentStatus::InTransit->value])
            ->select('s.ulid as id', 's.number', 's.name', 'sup.name as supplier', 's.status', 's.dispatch_date', 's.estimated_arrival_date', 's.tracking_reference', 's.container_number')
            ->selectRaw('CASE WHEN s.estimated_arrival_date < CURRENT_DATE THEN 1 ELSE 0 END as is_overdue');
        $this->dates($q, $request, 's.estimated_arrival_date');

        return [$q, [], false, 's.id'];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function arrived(Request $request): array
    {
        $q = $this->shipments($request)->whereIn('s.status', [
            ShipmentStatus::Arrived->value, ShipmentStatus::CustomsProcessing->value, ShipmentStatus::CustomsCleared->value,
            ShipmentStatus::PartiallyReceived->value, ShipmentStatus::FullyReceived->value,
        ])->select('s.ulid as id', 's.number', 's.name', 'sup.name as supplier', 's.status', 's.actual_arrival_date', 's.customs_clearance_date', 'w.name as warehouse');
        $this->dates($q, $request, 's.actual_arrival_date');

        return [$q, [], false, 's.id'];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function customsClearance(Request $request): array
    {
        $q = $this->shipments($request)->whereIn('s.status', [ShipmentStatus::Arrived->value, ShipmentStatus::CustomsProcessing->value, ShipmentStatus::CustomsCleared->value])
            ->select('s.ulid as id', 's.number', 's.name', 'sup.name as supplier', 's.status', 's.actual_arrival_date', 's.customs_clearance_date')
            ->selectRaw('DATEDIFF(COALESCE(s.customs_clearance_date, CURRENT_DATE), s.actual_arrival_date) as days_in_customs');
        $this->dates($q, $request, 's.actual_arrival_date');

        return [$q, [], false, 's.id'];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string, 4: list<string>} */
    private function shipmentItems(Request $request): array
    {
        $q = $this->shipments($request)->join('import_shipment_items as i', 'i.import_shipment_id', '=', 's.id')
            ->select('i.ulid as id', 's.number as shipment', 'sup.name as supplier', 's.status', 'i.part_number', 'i.description', 'i.quantity_ordered', 'i.quantity_shipped', 'i.currency_code', 'i.unit_price', 'i.line_value')
            ->selectRaw('COALESCE((SELECT SUM(gl.quantity_accepted) FROM import_shipment_grn_links l JOIN goods_received_notes g ON g.id = l.goods_received_note_id AND g.status = ? JOIN goods_received_note_lines gl ON gl.goods_received_note_id = g.id WHERE l.import_shipment_id = s.id AND gl.purchase_order_line_id = i.purchase_order_line_id), 0) as quantity_received', [GoodsReceiptStatus::Posted->value]);
        if ($v = $request->input('filter.part_number')) {
            $q->where('i.part_number', 'like', '%'.addcslashes((string) $v, '%_\\').'%');
        }
        $this->dates($q, $request, 's.created_at');

        return [$q, [], false, 'i.id', ['unit_price', 'line_value']];
    }

    // --- cost reports ----------------------------------------------------------------------------

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function costSummary(Request $request): array
    {
        $q = $this->costs($request)
            ->groupBy('cat.id', 'cat.code', 'cat.name', 'cat.cost_group', 'cat.capitalization_class')
            ->select('cat.code', 'cat.name as category', 'cat.cost_group', 'cat.capitalization_class')
            ->selectRaw('COUNT(*) as charges, SUM(c.base_amount) as base_amount, SUM(CASE WHEN c.is_estimate = 1 THEN c.base_amount ELSE 0 END) as estimated_amount, MAX(cat.id) as sort_key');

        return [$q, [], true, 'sort_key', ['base_amount', 'estimated_amount']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function freight(Request $request): array
    {
        return $this->costList($request, fn (Builder $q) => $q->where('cat.cost_group', 'freight'));
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function customs(Request $request): array
    {
        return $this->costList($request, fn (Builder $q) => $q->where('cat.cost_group', 'customs'));
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function otherCharges(Request $request): array
    {
        return $this->costList($request, fn (Builder $q) => $q->whereNotIn('cat.cost_group', ['freight', 'customs']));
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function unallocated(Request $request): array
    {
        return $this->costList($request, fn (Builder $q) => $q->whereNull('c.landed_cost_calculation_id'));
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function costsBySupplier(Request $request): array
    {
        $q = $this->costs($request)->groupBy('sup.id', 'sup.name')
            ->select('sup.name as supplier')
            ->selectRaw('COUNT(DISTINCT s.id) as shipments, COUNT(*) as charges, SUM(c.base_amount) as base_amount, MAX(sup.id) as sort_key');

        return [$q, [], true, 'sort_key', ['base_amount']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function costsByShipment(Request $request): array
    {
        $q = $this->costs($request)->groupBy('s.id', 's.number', 's.name', 'sup.name', 's.status')
            ->select('s.number as shipment', 's.name', 'sup.name as supplier', 's.status')
            ->selectRaw("COUNT(*) as charges, SUM(c.base_amount) as base_amount, SUM(CASE WHEN c.capitalization_class IN ('capitalized','non_recoverable_tax') THEN c.base_amount ELSE 0 END) as capitalised_amount, SUM(CASE WHEN c.is_estimate = 1 THEN c.base_amount ELSE 0 END) as estimated_amount, MAX(s.id) as sort_key");

        return [$q, [], true, 'sort_key', ['base_amount', 'capitalised_amount', 'estimated_amount']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function costsByDate(Request $request): array
    {
        $q = $this->costs($request)->groupByRaw("DATE_FORMAT(c.cost_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(c.cost_date, '%Y-%m') as month, COUNT(*) as charges, SUM(c.base_amount) as base_amount, MAX(c.cost_date) as sort_key");

        return [$q, [], true, 'sort_key', ['base_amount']];
    }

    // --- exchange rates and landed cost ----------------------------------------------------------

    /**
     * Per shipment and currency: the order rate against the invoice rate, and what each does to the base value of the invoice.
     * A difference is reported only; nothing is posted for it.
     *
     * @return array{0: Builder, 1: list<string>, 2: bool, 3: string}
     */
    private function rateVariance(Request $request): array
    {
        $q = $this->shipments($request)
            ->join('import_shipment_purchase_orders as po', 'po.import_shipment_id', '=', 's.id')
            ->join('import_shipment_invoices as si', function ($join): void {
                $join->on('si.import_shipment_id', '=', 's.id')->on('si.currency_code', '=', 'po.currency_code');
            })
            ->join('supplier_invoices as inv', 'inv.id', '=', 'si.supplier_invoice_id')
            ->join('purchase_orders as pord', 'pord.id', '=', 'po.purchase_order_id')
            ->whereNotNull('po.exchange_rate')->whereNotNull('si.exchange_rate')
            ->select('s.number as shipment', 'sup.name as supplier', 'pord.number as purchase_order', 'inv.internal_reference as invoice', 'po.currency_code', 'po.exchange_rate as order_rate', 'si.exchange_rate as invoice_rate', 'inv.total as invoice_total')
            ->selectRaw('ROUND(inv.total * po.exchange_rate, 4) as base_at_order_rate, ROUND(inv.total * si.exchange_rate, 4) as base_at_invoice_rate, ROUND(inv.total * si.exchange_rate, 4) - ROUND(inv.total * po.exchange_rate, 4) as rate_difference, si.id as sort_key');
        $this->dates($q, $request, 'inv.invoice_date');

        return [$q, ['rate_difference'], true, 'sort_key', ['order_rate', 'invoice_rate', 'invoice_total', 'base_at_order_rate', 'base_at_invoice_rate', 'rate_difference']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function landedCost(Request $request): array
    {
        $q = $this->calculations($request)
            ->select('lc.ulid as id', 'lc.number', 's.number as shipment', 'sup.name as supplier', 'lc.status', 'lc.purchase_total', 'lc.capitalized_total', 'lc.excluded_total', 'lc.rounding_total', 'lc.posted_total', 'lc.unabsorbed_total', 'lc.posted_at');
        if ($st = $request->input('filter.status')) {
            $q->where('lc.status', $st);
        }
        $this->dates($q, $request, 'lc.created_at');

        return [$q, ['purchase_total', 'capitalized_total', 'posted_total', 'unabsorbed_total'], true, 'lc.id', ['purchase_total', 'capitalized_total', 'excluded_total', 'rounding_total', 'posted_total', 'unabsorbed_total']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function productLandedCost(Request $request): array
    {
        $q = $this->calculations($request)
            ->join('import_landed_cost_lines as l', 'l.import_landed_cost_calculation_id', '=', 'lc.id')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->whereIn('lc.status', [CalculationStatus::Approved->value, CalculationStatus::Posted->value])
            ->select('l.id as id', 'lc.number as calculation', 's.number as shipment', 'lc.status', 'p.part_number', 'l.quantity', 'l.purchase_cost', 'l.allocated_freight', 'l.allocated_customs', 'l.allocated_insurance', 'l.allocated_other', 'l.allocated_total', 'l.total_landed_cost', 'l.landed_unit_cost', 'l.posted_value', 'l.unabsorbed_value');
        if ($v = $request->input('filter.part_number')) {
            $q->where('p.part_number', 'like', '%'.addcslashes((string) $v, '%_\\').'%');
        }
        $this->dates($q, $request, 'lc.created_at');

        return [$q, ['purchase_cost', 'allocated_total', 'total_landed_cost'], true, 'l.id', ['purchase_cost', 'allocated_freight', 'allocated_customs', 'allocated_insurance', 'allocated_other', 'allocated_total', 'total_landed_cost', 'landed_unit_cost', 'posted_value', 'unabsorbed_value']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function pendingApprovals(Request $request): array
    {
        $q = $this->calculations($request)->where('lc.status', CalculationStatus::PendingReview->value)
            ->select('lc.ulid as id', 'lc.number', 's.number as shipment', 'sup.name as supplier', 'lc.status', 'lc.purchase_total', 'lc.capitalized_total', 'lc.submitted_at');

        return [$q, ['capitalized_total'], true, 'lc.id', ['purchase_total', 'capitalized_total']];
    }

    /** @return array{0: Builder, 1: list<string>, 2: bool, 3: string} */
    private function adjustments(Request $request): array
    {
        $q = $this->calculations($request)->join('import_landed_cost_postings as p', 'p.import_landed_cost_calculation_id', '=', 'lc.id')
            ->select('p.ulid as id', 'p.number', 'p.kind', 'lc.number as calculation', 's.number as shipment', 'p.total_value', 'p.unabsorbed_value', 'p.reason', 'p.created_at');
        $this->dates($q, $request, 'p.created_at');

        return [$q, ['total_value', 'unabsorbed_value'], true, 'p.id', ['total_value', 'unabsorbed_value']];
    }

    // --- query building --------------------------------------------------------------------------

    private function shipments(Request $request): Builder
    {
        $user = $request->user();
        $q = DB::table('import_shipments as s')
            ->join('suppliers as sup', 'sup.id', '=', 's.supplier_id')
            ->join('warehouses as w', 'w.id', '=', 's.destination_warehouse_id')
            ->where('s.organization_id', $user->organizationId())
            ->whereIn('s.destination_warehouse_id', InventoryScope::warehouseIds($user)->toBase());
        if ($v = $request->input('filter.supplier_id')) {
            $q->where('sup.ulid', $v);
        }
        if ($v = $request->input('filter.status')) {
            $q->where('s.status', $v);
        }

        return $q;
    }

    private function costs(Request $request): Builder
    {
        $q = $this->shipments($request)
            ->join('import_shipment_costs as c', 'c.import_shipment_id', '=', 's.id')
            ->join('import_cost_categories as cat', 'cat.id', '=', 'c.import_cost_category_id')
            ->where('c.status', CostStatus::Active->value);
        $this->dates($q, $request, 'c.cost_date');

        return $q;
    }

    /**
     * @param  Closure(Builder): mixed  $scope
     * @return array{0: Builder, 1: list<string>, 2: bool, 3: string, 4: list<string>}
     */
    private function costList(Request $request, Closure $scope): array
    {
        $q = $this->costs($request);
        $scope($q);
        $q->select('c.ulid as id', 's.number as shipment', 'sup.name as supplier', 'cat.name as category', 'cat.cost_group', 'c.description', 'c.vendor_name', 'c.invoice_reference', 'c.cost_date', 'c.amount', 'c.currency_code', 'c.exchange_rate', 'c.base_amount', 'c.capitalization_class', 'c.is_estimate', 'c.assessment_reference')
            ->selectRaw('CASE WHEN c.landed_cost_calculation_id IS NULL THEN 0 ELSE 1 END as allocated');

        return [$q, ['base_amount'], true, 'c.id', ['amount', 'exchange_rate', 'base_amount']];
    }

    private function calculations(Request $request): Builder
    {
        $user = $request->user();
        $q = DB::table('import_landed_cost_calculations as lc')
            ->join('import_shipments as s', 's.id', '=', 'lc.import_shipment_id')
            ->join('suppliers as sup', 'sup.id', '=', 's.supplier_id')
            ->where('lc.organization_id', $user->organizationId())
            ->whereIn('s.destination_warehouse_id', InventoryScope::warehouseIds($user)->toBase());
        if ($v = $request->input('filter.supplier_id')) {
            $q->where('sup.ulid', $v);
        }

        return $q;
    }

    private function dates(Builder $q, Request $request, string $column): void
    {
        if ($f = $request->input('filter.date_from')) {
            $q->where($column, '>=', $f);
        }
        if ($t = $request->input('filter.date_to')) {
            $q->where($column, '<=', $t.' 23:59:59');
        }
    }

    private function sum(Builder $q, string $column): string
    {
        $source = clone $q;
        $source->columns = null;
        $source->orders = null;
        $source->groups = null;
        if ($column === 'rate_difference') {
            return (string) ($source->selectRaw('COALESCE(SUM(ROUND(inv.total * si.exchange_rate, 4) - ROUND(inv.total * po.exchange_rate, 4)), 0) as t')->value('t') ?? '0');
        }

        return (string) ($source->selectRaw('COALESCE(SUM('.$this->tableFor($column).'.'.$column.'), 0) as t')->value('t') ?? '0');
    }

    /** Which joined table owns a summed column (the reports above only sum these). */
    private function tableFor(string $column): string
    {
        return match ($column) {
            'purchase_total', 'capitalized_total', 'posted_total', 'unabsorbed_total' => 'lc',
            'total_value', 'unabsorbed_value' => 'p',
            'purchase_cost', 'allocated_total', 'total_landed_cost' => 'l',
            default => 'c',
        };
    }
}
