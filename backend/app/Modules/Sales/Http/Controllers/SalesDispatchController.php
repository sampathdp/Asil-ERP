<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Actions\ManageSalesDispatches;
use App\Modules\Sales\Enums\DispatchStatus;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Http\Controllers\Concerns\ResolvesSalesOrders;
use App\Modules\Sales\Http\Requests\SaveDispatchRequest;
use App\Modules\Sales\Http\Resources\SalesDispatchResource;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Models\SalesDispatch;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SalesDispatchController extends Controller
{
    use ResolvesSalesOrders;

    private const DETAIL = ['order', 'warehouse', 'posting:id,ulid,reference_number', 'poster:id,ulid,name', 'creator:id,ulid,name', 'items.orderItem', 'items.product:id,ulid', 'items.location'];

    /**
     * List dispatches. Search: number, delivery reference, vehicle, order number.
     * Filters: status, warehouse_id, sales_order_id, date_from, date_to. Sort: created_at, dispatch_date, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SalesDispatch::class);
        $user = $this->actor($request);

        $rows = ListQuery::for(
            SalesScope::documents($user, SalesDispatch::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['order', 'warehouse'])->withCount('items'),
            $request,
        )
            ->searchUsing(function (Builder $q, string $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('delivery_reference', 'like', $like)->orWhere('vehicle_number', 'like', $like)
                    ->orWhereIn('sales_order_id', SalesOrder::query()->select('id')->where('number', 'like', $like)));
            })
            ->filters([
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(DispatchStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'warehouse_id' => $this->warehouseFilter(),
                'sales_order_id' => fn (Builder $q, string $ulid) => $q->whereIn('sales_order_id', SalesOrder::query()->select('id')->where('ulid', $ulid)),
                'date_from' => fn (Builder $q, string $v) => $q->where('dispatch_date', '>=', $this->date($v)),
                'date_to' => fn (Builder $q, string $v) => $q->where('dispatch_date', '<=', $this->date($v)),
            ])
            ->sorts(['created_at' => 'created_at', 'dispatch_date' => 'dispatch_date', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return SalesDispatchResource::collection($rows);
    }

    /**
     * Create a draft dispatch of reserved quantities (no stock change until posted).
     */
    public function store(SaveDispatchRequest $request, ManageSalesDispatches $action): SalesDispatchResource
    {
        $user = $this->actor($request);
        $order = $this->orderInScope($user, (string) $request->validated('sales_order_id'));

        return $this->detail($action->create($user, $order, $request->validated()))->withMessage('Dispatch created.');
    }

    public function show(SalesDispatch $salesDispatch): SalesDispatchResource
    {
        Gate::authorize('view', $salesDispatch);

        return $this->detail($salesDispatch);
    }

    /**
     * Change a draft dispatch. Posted dispatches are immutable.
     */
    public function update(SaveDispatchRequest $request, SalesDispatch $salesDispatch, ManageSalesDispatches $action): SalesDispatchResource
    {
        return $this->detail($action->update($this->actor($request), $salesDispatch, $request->validated()))->withMessage('Dispatch updated.');
    }

    public function cancel(ReasonRequest $request, SalesDispatch $salesDispatch, ManageSalesDispatches $action): SalesDispatchResource
    {
        Gate::authorize('update', $salesDispatch);

        return $this->detail($action->cancel($this->actor($request), $salesDispatch, $request->reason()))->withMessage('Dispatch cancelled.');
    }

    /**
     * Post to stock: the dispatched quantities leave the warehouse through the stock ledger.
     */
    public function post(Request $request, SalesDispatch $salesDispatch, ManageSalesDispatches $action): SalesDispatchResource
    {
        Gate::authorize('post', $salesDispatch);

        return $this->detail($action->post($this->actor($request), $salesDispatch))->withMessage('Dispatch posted to stock.');
    }

    /**
     * Reverse a posted dispatch (reason required). Refused once invoiced or returned.
     */
    public function reverse(ReasonRequest $request, SalesDispatch $salesDispatch, ManageSalesDispatches $action): SalesDispatchResource
    {
        Gate::authorize('reverse', $salesDispatch);

        return $this->detail($action->reverse($this->actor($request), $salesDispatch, $request->reason()))->withMessage('Dispatch reversed.');
    }

    public function approvals(SalesDispatch $salesDispatch, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesDispatch);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::Dispatch, $salesDispatch));
    }

    public function history(Request $request, SalesDispatch $salesDispatch, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesDispatch);

        return RecordHistoryResource::collection($trail->for($salesDispatch, $request));
    }

    private function detail(SalesDispatch $dispatch): SalesDispatchResource
    {
        return SalesDispatchResource::make($dispatch->load(self::DETAIL)->loadCount('items'));
    }
}
