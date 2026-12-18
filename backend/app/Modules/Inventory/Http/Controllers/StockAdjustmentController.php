<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\Enums\StockAdjustmentStatus;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Inventory\Http\Requests\SaveStockAdjustmentLineRequest;
use App\Modules\Inventory\Http\Requests\SaveStockAdjustmentRequest;
use App\Modules\Inventory\Http\Resources\StockAdjustmentLineResource;
use App\Modules\Inventory\Http\Resources\StockAdjustmentResource;
use App\Modules\Inventory\InventoryPermissions;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockAdjustmentLine;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class StockAdjustmentController extends Controller
{
    use ResolvesInventoryRecords;

    private const DETAIL = [
        'warehouse', 'creator:id,ulid,name', 'submitter:id,ulid,name', 'approver:id,ulid,name', 'rejecter:id,ulid,name',
        'reverser:id,ulid,name', 'posting:id,ulid,reference_number', 'reversalPosting:id,ulid,reference_number',
        'lines.product.unit', 'lines.location',
    ];

    /**
     * List stock adjustments.
     *
     * Search: number. Filters: status, reason, warehouse_id, date_from, date_to.
     * Sort: created_at, transaction_date, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', StockAdjustment::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $adjustments = ListQuery::for(
            StockAdjustment::query()
                ->where('organization_id', $user->organizationId())
                ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['warehouse', 'creator:id,ulid,name', 'approver:id,ulid,name'])
                ->withCount('lines'),
            $request,
        )
            ->searchable(['number'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(StockAdjustmentStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'reason' => function (Builder $query, string $value): void {
                    $this->assertEnum(AdjustmentReason::class, $value, 'filter');
                    $query->where('reason', $value);
                },
                'warehouse_id' => $this->warehouseFilter(),
                'date_from' => fn (Builder $query, string $value) => $query->where('transaction_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('transaction_date', '<=', $this->date($value)),
            ])
            ->sorts(['created_at' => 'created_at', 'transaction_date' => 'transaction_date', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return StockAdjustmentResource::collection($adjustments);
    }

    /**
     * Start a draft adjustment for a warehouse.
     */
    public function store(SaveStockAdjustmentRequest $request, ManageStockAdjustments $action): StockAdjustmentResource
    {
        /** @var OrganizationMember $user */
        $user = $request->user();
        if (! $user->can(InventoryPermissions::ADJUSTMENTS_CREATE)) {
            throw new AuthorizationException;
        }
        $warehouse = $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id');

        $adjustment = $action->create(
            $user,
            $warehouse,
            (string) $request->validated('transaction_date'),
            AdjustmentReason::from((string) $request->validated('reason')),
            $request->validated('notes'),
        );

        return $this->detail($adjustment)->withMessage('Stock adjustment created.');
    }

    /**
     * Show an adjustment with its lines.
     */
    public function show(StockAdjustment $stockAdjustment): StockAdjustmentResource
    {
        Gate::authorize('view', $stockAdjustment);

        return $this->detail($stockAdjustment);
    }

    /**
     * Change the header of a draft or rejected adjustment.
     */
    public function update(SaveStockAdjustmentRequest $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentResource
    {
        $adjustment = $action->update(
            $stockAdjustment,
            (string) $request->validated('transaction_date'),
            AdjustmentReason::from((string) $request->validated('reason')),
            $request->validated('notes'),
        );

        return $this->detail($adjustment)->withMessage('Stock adjustment updated.');
    }

    /**
     * Add a line to a draft or rejected adjustment.
     */
    public function storeLine(SaveStockAdjustmentLineRequest $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentLineResource
    {
        $line = $action->addLine($stockAdjustment, $request->validated());

        return StockAdjustmentLineResource::make($line->load(['product.unit', 'location']))->withMessage('Line added.');
    }

    /**
     * Change a line of a draft or rejected adjustment.
     */
    public function updateLine(SaveStockAdjustmentLineRequest $request, StockAdjustment $stockAdjustment, StockAdjustmentLine $line, ManageStockAdjustments $action): StockAdjustmentLineResource
    {
        $line = $action->updateLine($stockAdjustment, $line, $request->validated());

        return StockAdjustmentLineResource::make($line->load(['product.unit', 'location']))->withMessage('Line updated.');
    }

    /**
     * Remove a line from a draft or rejected adjustment.
     */
    public function destroyLine(StockAdjustment $stockAdjustment, StockAdjustmentLine $line, ManageStockAdjustments $action): JsonResponse
    {
        Gate::authorize('prepare', $stockAdjustment);
        $action->removeLine($stockAdjustment, $line);

        return ApiResponse::message('Line removed.');
    }

    /**
     * Submit for approval.
     */
    public function submit(Request $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentResource
    {
        Gate::authorize('prepare', $stockAdjustment);

        return $this->detail($action->submit($this->actor($request), $stockAdjustment))->withMessage('Stock adjustment submitted for approval.');
    }

    /**
     * Cancel a draft, submitted or rejected adjustment (optional reason).
     */
    public function cancel(OptionalReasonRequest $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentResource
    {
        Gate::authorize('prepare', $stockAdjustment);

        return $this->detail($action->cancel($this->actor($request), $stockAdjustment, $request->reason()))->withMessage('Stock adjustment cancelled.');
    }

    /**
     * Approve and post the stock change (not allowed for the creator).
     */
    public function approve(Request $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentResource
    {
        Gate::authorize('approve', $stockAdjustment);

        return $this->detail($action->approve($this->actor($request), $stockAdjustment))->withMessage('Stock adjustment approved and posted.');
    }

    /**
     * Reject a submitted adjustment (reason required); it can be corrected and resubmitted.
     */
    public function reject(ReasonRequest $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentResource
    {
        Gate::authorize('approve', $stockAdjustment);

        return $this->detail($action->reject($this->actor($request), $stockAdjustment, $request->reason()))->withMessage('Stock adjustment rejected.');
    }

    /**
     * Reverse a posted adjustment with an opposite posting (reason required).
     */
    public function reverse(ReasonRequest $request, StockAdjustment $stockAdjustment, ManageStockAdjustments $action): StockAdjustmentResource
    {
        Gate::authorize('reverse', $stockAdjustment);

        return $this->detail($action->reverse($this->actor($request), $stockAdjustment, $request->reason()))->withMessage('Stock adjustment reversed.');
    }

    /**
     * Change history (newest first).
     */
    public function history(Request $request, StockAdjustment $stockAdjustment, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $stockAdjustment);

        return RecordHistoryResource::collection($trail->for($stockAdjustment, $request));
    }

    private function detail(StockAdjustment $adjustment): StockAdjustmentResource
    {
        return StockAdjustmentResource::make($adjustment->load(self::DETAIL)->loadCount('lines'));
    }

    private function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }
}
