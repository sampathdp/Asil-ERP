<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Actions\ManageSalesPicks;
use App\Modules\Sales\Enums\PickStatus;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Http\Controllers\Concerns\ResolvesSalesOrders;
use App\Modules\Sales\Http\Requests\ConfirmPickRequest;
use App\Modules\Sales\Http\Requests\CreatePickRequest;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Http\Resources\SalesPickResource;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesPick;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SalesPickController extends Controller
{
    use ResolvesSalesOrders;

    private const DETAIL = ['order', 'warehouse', 'picker:id,ulid,name', 'creator:id,ulid,name', 'items.product:id,ulid', 'items.location', 'items.orderItem:id,ulid'];

    /**
     * List picking lists. Search: number, order number. Filters: status, warehouse_id, sales_order_id. Sort: created_at, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SalesPick::class);
        $user = $this->actor($request);

        $rows = ListQuery::for(
            SalesScope::documents($user, SalesPick::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['order', 'warehouse', 'picker:id,ulid,name'])->withCount('items'),
            $request,
        )
            ->searchUsing(fn (Builder $q, string $term) => $q->where(fn (Builder $w) => $w->where('number', 'like', '%'.addcslashes($term, '%_\\').'%')
                ->orWhereIn('sales_order_id', SalesOrder::query()->select('id')->where('number', 'like', '%'.addcslashes($term, '%_\\').'%'))))
            ->filters([
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(PickStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'warehouse_id' => $this->warehouseFilter(),
                'sales_order_id' => fn (Builder $q, string $ulid) => $q->whereIn('sales_order_id', SalesOrder::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['created_at' => 'created_at', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return SalesPickResource::collection($rows);
    }

    /**
     * Generate a picking list from what is reserved for an order and not yet on an open list.
     */
    public function store(CreatePickRequest $request, ManageSalesPicks $action): SalesPickResource
    {
        $user = $this->actor($request);
        $pick = $action->create($user, $this->orderInScope($user, (string) $request->validated('sales_order_id')), $request->validated('notes'));

        return $this->detail($pick)->withMessage('Picking list created.');
    }

    public function show(SalesPick $salesPick): SalesPickResource
    {
        Gate::authorize('view', $salesPick);

        return $this->detail($salesPick);
    }

    /**
     * Confirm picked quantities (partial picking records the shortage).
     */
    public function confirm(ConfirmPickRequest $request, SalesPick $salesPick, ManageSalesPicks $action): SalesPickResource
    {
        Gate::authorize('confirm', $salesPick);

        return $this->detail($action->confirm($this->actor($request), $salesPick, $request->validated('lines')))->withMessage('Picking confirmed.');
    }

    public function cancel(ReasonRequest $request, SalesPick $salesPick, ManageSalesPicks $action): SalesPickResource
    {
        Gate::authorize('cancel', $salesPick);

        return $this->detail($action->cancel($this->actor($request), $salesPick, $request->reason()))->withMessage('Picking list cancelled.');
    }

    public function approvals(SalesPick $salesPick, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesPick);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::Pick, $salesPick));
    }

    private function detail(SalesPick $pick): SalesPickResource
    {
        return SalesPickResource::make($pick->load(self::DETAIL)->loadCount('items'));
    }
}
