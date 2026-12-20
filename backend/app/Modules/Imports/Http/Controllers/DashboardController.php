<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Imports\Enums\CostStatus;
use App\Modules\Imports\Enums\ShipmentStatus;
use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Inventory\Services\InventoryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /**
     * Work counts, arrivals and cost overview. Cost figures need import_costs.view;
     * landed-cost counts need landed_costs.view.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user?->can(P::SHIPMENTS_VIEW), 403);

        $scope = fn () => DB::table('import_shipments as s')
            ->where('s.organization_id', $user->organizationId())
            ->whereIn('s.destination_warehouse_id', InventoryScope::warehouseIds($user)->toBase());

        $byStatus = $scope()->groupBy('s.status')->selectRaw('s.status, COUNT(*) as n')->pluck('n', 'status')->all();
        $count = fn (array $statuses) => array_sum(array_map(fn (ShipmentStatus $s) => (int) ($byStatus[$s->value] ?? 0), $statuses));

        $data = [
            'total_shipments' => array_sum(array_map('intval', $byStatus)),
            'draft' => $count([ShipmentStatus::Draft]),
            'pending_approval' => $count([ShipmentStatus::PendingApproval]),
            'in_transit' => $count([ShipmentStatus::Booked, ShipmentStatus::InTransit]),
            'arrived' => $count([ShipmentStatus::Arrived]),
            'pending_customs' => $count([ShipmentStatus::Arrived, ShipmentStatus::CustomsProcessing]),
            'customs_cleared' => $count([ShipmentStatus::CustomsCleared]),
            'partially_received' => $count([ShipmentStatus::PartiallyReceived]),
            'fully_received' => $count([ShipmentStatus::FullyReceived]),
            'by_status' => $byStatus,
            'arrivals' => $scope()->join('suppliers as sup', 'sup.id', '=', 's.supplier_id')
                ->whereIn('s.status', [ShipmentStatus::Booked->value, ShipmentStatus::InTransit->value])
                ->whereNotNull('s.estimated_arrival_date')
                ->orderBy('s.estimated_arrival_date')->limit(8)
                ->get(['s.ulid as id', 's.number', 's.name', 'sup.name as supplier', 's.status', 's.estimated_arrival_date'])
                ->map(fn ($r) => (array) $r + ['is_overdue' => $r->estimated_arrival_date < now()->toDateString()])->all(),
            'recent' => $scope()->join('suppliers as sup', 'sup.id', '=', 's.supplier_id')
                ->orderByDesc('s.updated_at')->limit(8)
                ->get(['s.ulid as id', 's.number', 's.name', 'sup.name as supplier', 's.status', 's.updated_at'])->map(fn ($r) => (array) $r)->all(),
        ];

        if ($user->can(P::LANDED_VIEW)) {
            $calc = DB::table('import_landed_cost_calculations as lc')
                ->where('lc.organization_id', $user->organizationId())
                ->whereIn('lc.import_shipment_id', $scope()->select('s.id'));
            $data['pending_landed_cost_reviews'] = (clone $calc)->where('lc.status', CalculationStatus::PendingReview->value)->count();
            $data['unposted_landed_cost'] = (clone $calc)->whereIn('lc.status', [CalculationStatus::Draft->value, CalculationStatus::PendingReview->value, CalculationStatus::Approved->value])->count();
        }

        if ($user->can(P::COSTS_VIEW) && $user->can(P::REPORTS_VIEW_FINANCIALS)) {
            $data['cost_overview'] = DB::table('import_shipment_costs as c')
                ->join('import_cost_categories as cat', 'cat.id', '=', 'c.import_cost_category_id')
                ->where('c.organization_id', $user->organizationId())
                ->whereIn('c.import_shipment_id', $scope()->select('s.id'))
                ->where('c.status', CostStatus::Active->value)
                ->groupBy('cat.cost_group')
                ->selectRaw('cat.cost_group, COUNT(*) as charges, SUM(c.base_amount) as base_amount, SUM(CASE WHEN c.is_estimate = 1 THEN c.base_amount ELSE 0 END) as estimated_amount')
                ->get()->map(fn ($r) => (array) $r)->all();
        }

        return response()->json(['success' => true, 'data' => $data]);
    }
}
