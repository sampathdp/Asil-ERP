<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Imports\Actions\ManageLandedCosts;
use App\Modules\Imports\Enums\CalculationStatus;
use App\Modules\Imports\Http\Controllers\Concerns\ResolvesImportRecords;
use App\Modules\Imports\Http\Resources\CalculationResource;
use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Imports\Models\ImportLandedCostCalculation;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class LandedCostController extends Controller
{
    use ResolvesImportRecords;

    private const DETAIL = [
        'shipment', 'creator:id,ulid,name', 'approver:id,ulid,name',
        'lines.item', 'lines.product', 'allocations.cost', 'allocations.item', 'postings.posting',
    ];

    /**
     * Landed-cost calculations of the organisation (filter status, shipment_id).
     */
    public function all(Request $request): AnonymousResourceCollection
    {
        abort_unless($request->user()?->can(P::LANDED_VIEW), 403);
        $user = $this->actor($request);

        $items = ListQuery::for(
            ImportLandedCostCalculation::query()
                ->where('organization_id', $user->organizationId())
                ->whereIn('import_shipment_id', ImportShipment::query()->select('id')->whereIn('destination_warehouse_id', InventoryScope::warehouseIds($user)))
                ->with('shipment'),
            $request,
        )
            ->searchable(['number'])
            ->filters([
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(CalculationStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'shipment_id' => fn (Builder $q, string $ulid) => $q->whereIn('import_shipment_id', ImportShipment::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['created_at' => 'created_at', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return CalculationResource::collection($items);
    }

    public function index(Request $request, ImportShipment $shipment): AnonymousResourceCollection
    {
        Gate::authorize('viewLandedCosts', $shipment);

        return CalculationResource::collection($shipment->calculations()->with('shipment')->get());
    }

    /**
     * Prepare a draft calculation from the shipment's items and unallocated charges.
     */
    public function store(Request $request, ImportShipment $shipment, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('createLandedCost', $shipment);

        return $this->detail($action->create($this->actor($request), $shipment))->withMessage('Landed-cost calculation prepared.');
    }

    public function show(Request $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation): CalculationResource
    {
        Gate::authorize('view', $calculation);

        return $this->detail($calculation);
    }

    public function recalculate(Request $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('update', $calculation);

        return $this->detail($action->recalculate($this->actor($request), $calculation))->withMessage('Calculation refreshed.');
    }

    public function submit(Request $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('submit', $calculation);

        return $this->detail($action->submit($this->actor($request), $calculation))->withMessage('Submitted for review.');
    }

    public function reject(ReasonRequest $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('approve', $calculation);

        return $this->detail($action->reject($this->actor($request), $calculation, $request->reason()))->withMessage('Returned to draft.');
    }

    /**
     * Approve (never the preparer or the submitter).
     */
    public function approve(Request $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('approve', $calculation);

        return $this->detail($action->approve($this->actor($request), $calculation))->withMessage('Landed cost approved.');
    }

    public function cancel(ReasonRequest $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('update', $calculation);

        return $this->detail($action->cancel($this->actor($request), $calculation, $request->reason()))->withMessage('Calculation cancelled.');
    }

    /**
     * Post the approved calculation to inventory valuation (value only, once).
     */
    public function post(Request $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('post', $calculation);

        return $this->detail($action->post($this->actor($request), $calculation))->withMessage('Landed cost posted to inventory valuation.');
    }

    public function reverse(ReasonRequest $request, ImportShipment $shipment, ImportLandedCostCalculation $calculation, ManageLandedCosts $action): CalculationResource
    {
        Gate::authorize('reverse', $calculation);

        return $this->detail($action->reverse($this->actor($request), $calculation, $request->reason()))->withMessage('Landed cost reversed.');
    }

    private function detail(ImportLandedCostCalculation $calculation): CalculationResource
    {
        $created = $calculation->wasRecentlyCreated;
        $calculation = $calculation->fresh() ?? $calculation;
        $calculation->wasRecentlyCreated = $created;
        $calculation->load(self::DETAIL);
        if ($calculation->status->isActive() && $calculation->status !== CalculationStatus::Posted) {
            $calculation->setAttribute('readiness', app(ManageLandedCosts::class)->readiness($calculation));
        }

        return CalculationResource::make($calculation);
    }
}
