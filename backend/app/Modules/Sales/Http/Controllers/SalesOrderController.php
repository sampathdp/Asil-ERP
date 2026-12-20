<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Http\Controllers\ResolvesInventoryRecords;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Actions\ManageSalesOrders;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesOrderStatus;
use App\Modules\Sales\Http\Requests\ReleaseReservationRequest;
use App\Modules\Sales\Http\Requests\ReserveSalesOrderRequest;
use App\Modules\Sales\Http\Requests\ReviseSalesOrderRequest;
use App\Modules\Sales\Http\Requests\SaveSalesOrderRequest;
use App\Modules\Sales\Http\Requests\SubmitSalesOrderRequest;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Http\Resources\SalesOrderResource;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesOrderRevision;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SalesOrderController extends Controller
{
    use ResolvesInventoryRecords;

    private const DETAIL = ['customer:id,ulid', 'representative', 'warehouse', 'creator:id,ulid,name', 'approver:id,ulid,name', 'items.product:id,ulid'];

    /**
     * List sales orders (own customers only unless sales_orders.view_all).
     *
     * Search: number, customer name or code, customer reference. Filters: status, sales_channel, payment_terms,
     * customer_id, sales_representative_id, warehouse_id, product_id, part_number, date_from, date_to,
     * open (1 = approved and not yet fully dispatched).
     * Sort: created_at, order_date, number, total.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SalesOrder::class);
        $user = $this->actor($request);

        $orders = ListQuery::for(
            SalesScope::documents($user, SalesOrder::query())
                ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['customer:id,ulid', 'representative', 'warehouse', 'creator:id,ulid,name'])
                ->withCount('items'),
            $request,
        )
            ->searchable(['number', 'customer_name', 'customer_code', 'customer_reference'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(SalesOrderStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'sales_channel' => function (Builder $query, string $value): void {
                    $this->assertEnum(SalesChannel::class, $value, 'filter');
                    $query->where('sales_channel', $value);
                },
                'payment_terms' => fn (Builder $query, string $value) => $query->where('payment_terms', $value),
                'customer_id' => fn (Builder $query, string $ulid) => $query->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $ulid)),
                'sales_representative_id' => fn (Builder $query, string $ulid) => $query->whereIn('sales_representative_id', SalesRepresentative::query()->select('id')->where('ulid', $ulid)),
                'warehouse_id' => $this->warehouseFilter(),
                'product_id' => fn (Builder $query, string $ulid) => $query->whereHas('items', fn (Builder $l) => $this->productFilters()['product_id']($l, $ulid)),
                'part_number' => fn (Builder $query, string $value) => $query->whereHas('items', fn (Builder $l) => $this->productFilters()['part_number']($l, $value)),
                'date_from' => fn (Builder $query, string $value) => $query->where('order_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('order_date', '<=', $this->date($value)),
                'open' => fn (Builder $query, string $value) => $value === '1'
                    ? $query->whereIn('status', [SalesOrderStatus::Approved->value, SalesOrderStatus::PartiallyReserved->value, SalesOrderStatus::Reserved->value, SalesOrderStatus::Picking->value, SalesOrderStatus::PartiallyDispatched->value])
                    : null,
            ])
            ->sorts(['created_at' => 'created_at', 'order_date' => 'order_date', 'number' => 'number', 'total' => 'total'], ['-created_at'])
            ->paginate();

        return SalesOrderResource::collection($orders);
    }

    /**
     * Create a draft order. Prices are taken from the price lists and totals are calculated here.
     */
    public function store(SaveSalesOrderRequest $request, ManageSalesOrders $action): SalesOrderResource
    {
        $user = $this->actor($request);
        $order = $action->create($user, $this->customer($user, (string) $request->validated('customer_id')), $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id'), $request->validated());

        return $this->detail($order)->withMessage('Sales order created.');
    }

    public function show(SalesOrder $salesOrder): SalesOrderResource
    {
        Gate::authorize('view', $salesOrder);

        return $this->detail($salesOrder);
    }

    /**
     * Change a draft order.
     */
    public function update(SaveSalesOrderRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        $user = $this->actor($request);
        $order = $action->update($user, $salesOrder, $this->customer($user, (string) $request->validated('customer_id')), $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id'), $request->validated());

        return $this->detail($order)->withMessage('Sales order updated.');
    }

    /**
     * Submit for approval. Runs the credit check (see credit_check on the order for what could be verified).
     */
    public function submit(SubmitSalesOrderRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('submit', $salesOrder);

        return $this->detail($action->submit($this->actor($request), $salesOrder, $request->validated('credit_override_reason')))->withMessage('Sales order submitted.');
    }

    /**
     * Approve (never the creator or the submitter).
     */
    public function approve(Request $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('approve', $salesOrder);

        return $this->detail($action->approve($this->actor($request), $salesOrder))->withMessage('Sales order approved.');
    }

    public function reject(ReasonRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('reject', $salesOrder);

        return $this->detail($action->reject($this->actor($request), $salesOrder, $request->reason()))->withMessage('Sales order rejected.');
    }

    /**
     * Send a submitted order back to draft.
     */
    public function returnToDraft(ReasonRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('reject', $salesOrder);

        return $this->detail($action->returnToDraft($this->actor($request), $salesOrder, $request->reason()))->withMessage('Sales order returned to draft.');
    }

    /**
     * Cancel an order that has no dispatched goods; releases its reservations.
     */
    public function cancel(ReasonRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('cancel', $salesOrder);

        return $this->detail($action->cancel($this->actor($request), $salesOrder, $request->reason()))->withMessage('Sales order cancelled.');
    }

    /**
     * Revise an approved order (reason required). Never below dispatched or invoiced quantities.
     */
    public function revise(ReviseSalesOrderRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('revise', $salesOrder);

        return $this->detail($action->revise($this->actor($request), $salesOrder, $request->validated('lines'), (string) $request->validated('reason'), $request->validated('credit_override_reason')))->withMessage('Sales order revised.');
    }

    /**
     * Reserve stock at the order warehouse. Partial when stock is short; never over-reserves.
     */
    public function reserve(ReserveSalesOrderRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('reserve', $salesOrder);

        return $this->detail($action->reserve($this->actor($request), $salesOrder, $request->validated('line_ids')))->withMessage('Stock reserved.');
    }

    /**
     * Release reservations (whole order, one line, or part of a line).
     */
    public function release(ReleaseReservationRequest $request, SalesOrder $salesOrder, ManageSalesOrders $action): SalesOrderResource
    {
        Gate::authorize('release', $salesOrder);

        return $this->detail($action->release($this->actor($request), $salesOrder, (string) $request->validated('reason'), $request->validated('line_id'), $request->validated('quantity')))->withMessage('Reservation released.');
    }

    public function approvals(SalesOrder $salesOrder, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesOrder);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::SalesOrder, $salesOrder));
    }

    public function history(Request $request, SalesOrder $salesOrder, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesOrder);

        return RecordHistoryResource::collection($trail->for($salesOrder, $request));
    }

    /**
     * Revisions of an approved order with before and after snapshots.
     */
    public function revisions(SalesOrder $salesOrder): JsonResponse
    {
        Gate::authorize('view', $salesOrder);

        $rows = SalesOrderRevision::query()->where('sales_order_id', $salesOrder->id)->orderBy('revision_no')->get()->map(fn (SalesOrderRevision $r) => [
            'id' => $r->ulid,
            'revision_no' => $r->revision_no,
            'reason' => $r->reason,
            'created_at' => $r->created_at->toIso8601String(),
        ]);

        return ApiResponse::message('Revisions.', ['revisions' => $rows]);
    }

    private function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }

    private function customer(OrganizationMember $user, string $ulid): Customer
    {
        $customer = SalesScope::customers($user, Customer::query())->where('ulid', $ulid)->first();
        if ($customer === null) {
            throw ValidationException::withMessages(['customer_id' => 'The selected customer does not exist or is not assigned to you.']);
        }

        return $customer;
    }

    private function detail(SalesOrder $order): SalesOrderResource
    {
        return SalesOrderResource::make($order->load(self::DETAIL)->loadCount('items'));
    }
}
