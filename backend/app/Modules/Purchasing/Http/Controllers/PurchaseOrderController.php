<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Actions\ManagePurchaseOrders;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\PurchaseOrderStatus;
use App\Modules\Purchasing\Http\Controllers\Concerns\ResolvesPurchasingRecords;
use App\Modules\Purchasing\Http\Requests\RevisionRequest;
use App\Modules\Purchasing\Http\Requests\SavePurchaseOrderRequest;
use App\Modules\Purchasing\Http\Resources\PurchaseOrderResource;
use App\Modules\Purchasing\Http\Resources\PurchaseOrderRevisionResource;
use App\Modules\Purchasing\Http\Resources\StatusHistoryResource;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderRevision;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class PurchaseOrderController extends Controller
{
    use ResolvesPurchasingRecords;

    private const DETAIL = [
        'supplier', 'supplierTerms', 'warehouse', 'location', 'creator:id,ulid,name', 'submitter:id,ulid,name',
        'approver:id,ulid,name', 'lines.product',
    ];

    /**
     * List purchase orders.
     *
     * Search: number, supplier reference, internal reference. Filters: status, supplier_id, warehouse_id,
     * product_id, part_number, date_from, date_to, open (1 = approved and not yet fully received).
     * Sort: created_at, order_date, number, expected_delivery_date.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', PurchaseOrder::class);
        $user = $this->actor($request);

        $orders = ListQuery::for(
            PurchaseOrder::query()
                ->where('organization_id', $user->organizationId())
                ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['supplier', 'warehouse', 'creator:id,ulid,name'])
                ->withCount('lines'),
            $request,
        )
            ->searchable(['number', 'supplier_reference', 'internal_reference'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(PurchaseOrderStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'supplier_id' => $this->supplierFilter(),
                'warehouse_id' => $this->warehouseFilter(),
                'product_id' => fn (Builder $query, string $ulid) => $query->whereHas('lines', fn (Builder $l) => $l->whereIn('product_id', Product::query()->select('id')->where('ulid', $ulid))),
                'part_number' => fn (Builder $query, string $value) => $query->whereHas('lines', fn (Builder $l) => $this->productFilters()['part_number']($l, $value)),
                'date_from' => fn (Builder $query, string $value) => $query->where('order_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('order_date', '<=', $this->date($value)),
                'open' => fn (Builder $query, string $value) => $value === '1'
                    ? $query->whereIn('status', [PurchaseOrderStatus::Approved->value, PurchaseOrderStatus::PartiallyReceived->value])
                    : null,
            ])
            ->sorts(['created_at' => 'created_at', 'order_date' => 'order_date', 'number' => 'number', 'expected_delivery_date' => 'expected_delivery_date'], ['-created_at'])
            ->paginate();

        return PurchaseOrderResource::collection($orders);
    }

    /**
     * Create a draft purchase order. It does not change stock.
     */
    public function store(SavePurchaseOrderRequest $request, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        $user = $this->actor($request);
        $warehouse = $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id');

        return $this->detail($action->create($user, $warehouse, $request->validated()))->withMessage('Purchase order created.');
    }

    /**
     * Show an order with its lines and receiving progress.
     */
    public function show(PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        Gate::authorize('view', $purchaseOrder);

        return $this->detail($purchaseOrder);
    }

    /**
     * Replace the header and lines of a draft or rejected order.
     */
    public function update(SavePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        $user = $this->actor($request);
        $warehouse = $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id');

        return $this->detail($action->update($user, $purchaseOrder, $warehouse, $request->validated()))->withMessage('Purchase order updated.');
    }

    /**
     * Submit (or resubmit after rejection) for approval.
     */
    public function submit(Request $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('submit', $purchaseOrder);

        return $this->detail($action->submit($this->actor($request), $purchaseOrder))->withMessage('Purchase order submitted for approval.');
    }

    /**
     * Approve (never the creator or the submitter).
     */
    public function approve(Request $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('approve', $purchaseOrder);

        return $this->detail($action->approve($this->actor($request), $purchaseOrder))->withMessage('Purchase order approved.');
    }

    /**
     * Reject a submitted order (reason required).
     */
    public function reject(ReasonRequest $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('reject', $purchaseOrder);

        return $this->detail($action->reject($this->actor($request), $purchaseOrder, $request->reason()))->withMessage('Purchase order rejected.');
    }

    /**
     * Cancel an order; after approval a reason is required and received quantities stay.
     */
    public function cancel(OptionalReasonRequest $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('cancel', $purchaseOrder);

        return $this->detail($action->cancel($this->actor($request), $purchaseOrder, $request->reason()))->withMessage('Purchase order cancelled.');
    }

    /**
     * Close an approved order that will receive no more goods.
     */
    public function close(OptionalReasonRequest $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('cancel', $purchaseOrder);

        return $this->detail($action->close($this->actor($request), $purchaseOrder, $request->reason()))->withMessage('Purchase order closed.');
    }

    /**
     * Approval and status history (oldest first).
     */
    public function approvals(PurchaseOrder $purchaseOrder, StatusHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $purchaseOrder);

        return StatusHistoryResource::collection($history->for(DocumentKind::PurchaseOrder, $purchaseOrder));
    }

    /**
     * Field-level change history.
     */
    public function history(Request $request, PurchaseOrder $purchaseOrder, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $purchaseOrder);

        return RecordHistoryResource::collection($trail->for($purchaseOrder, $request));
    }

    /**
     * Revisions of an order.
     */
    public function revisions(PurchaseOrder $purchaseOrder): AnonymousResourceCollection
    {
        Gate::authorize('view', $purchaseOrder);

        return PurchaseOrderRevisionResource::collection(
            $purchaseOrder->revisions()->with(['requester:id,ulid,name', 'decider:id,ulid,name'])->get(),
        );
    }

    /**
     * Request a revision of an approved order (another user must approve it).
     */
    public function requestRevision(RevisionRequest $request, PurchaseOrder $purchaseOrder, ManagePurchaseOrders $action): PurchaseOrderRevisionResource
    {
        Gate::authorize('amend', $purchaseOrder);
        $revision = $action->requestRevision($this->actor($request), $purchaseOrder, $request->reason(), $request->safe()->except('reason'));

        return PurchaseOrderRevisionResource::make($revision->load(['requester:id,ulid,name', 'decider:id,ulid,name']))->withMessage('Revision requested.');
    }

    /**
     * Approve a revision and apply it (never the requester).
     */
    public function approveRevision(Request $request, PurchaseOrder $purchaseOrder, PurchaseOrderRevision $revision, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('approve', $purchaseOrder);

        return $this->detail($action->approveRevision($this->actor($request), $purchaseOrder, $revision))->withMessage('Revision approved and applied.');
    }

    /**
     * Reject a revision (reason required).
     */
    public function rejectRevision(ReasonRequest $request, PurchaseOrder $purchaseOrder, PurchaseOrderRevision $revision, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('approve', $purchaseOrder);

        return $this->detail($action->rejectRevision($this->actor($request), $purchaseOrder, $revision, $request->reason()))->withMessage('Revision rejected.');
    }

    /**
     * Withdraw a pending revision.
     */
    public function cancelRevision(OptionalReasonRequest $request, PurchaseOrder $purchaseOrder, PurchaseOrderRevision $revision, ManagePurchaseOrders $action): PurchaseOrderResource
    {
        Gate::authorize('amend', $purchaseOrder);

        return $this->detail($action->cancelRevision($this->actor($request), $purchaseOrder, $revision, $request->reason()))->withMessage('Revision withdrawn.');
    }

    private function detail(PurchaseOrder $order): PurchaseOrderResource
    {
        $order->load(self::DETAIL)->loadCount('lines');
        $order->lines->each(fn ($line) => $line->setRelation('order', $order));

        return PurchaseOrderResource::make($order);
    }
}
