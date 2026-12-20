<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Actions\ManageGoodsReceipts;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\GoodsReceiptStatus;
use App\Modules\Purchasing\Http\Controllers\Concerns\ResolvesPurchasingRecords;
use App\Modules\Purchasing\Http\Requests\SaveGoodsReceiptRequest;
use App\Modules\Purchasing\Http\Resources\GoodsReceiptResource;
use App\Modules\Purchasing\Http\Resources\StatusHistoryResource;
use App\Modules\Purchasing\Models\GoodsReceivedNote;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GoodsReceiptController extends Controller
{
    use ResolvesPurchasingRecords;

    private const DETAIL = [
        'order', 'supplier', 'warehouse', 'location', 'receiver:id,ulid,name', 'creator:id,ulid,name',
        'approver:id,ulid,name', 'poster:id,ulid,name', 'posting:id,ulid,reference_number',
        'lines.orderLine', 'lines.product', 'lines.location',
    ];

    /**
     * List goods received notes.
     *
     * Search: number, delivery note reference. Filters: status, supplier_id, warehouse_id, purchase_order_id,
     * product_id, part_number, date_from, date_to, outstanding (1 = not yet posted).
     * Sort: created_at, received_date, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', GoodsReceivedNote::class);
        $user = $this->actor($request);

        $notes = ListQuery::for(
            GoodsReceivedNote::query()
                ->where('organization_id', $user->organizationId())
                ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['order', 'supplier', 'warehouse', 'creator:id,ulid,name'])
                ->withCount('lines'),
            $request,
        )
            ->searchable(['number', 'delivery_note_reference'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(GoodsReceiptStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'supplier_id' => $this->supplierFilter(),
                'warehouse_id' => $this->warehouseFilter(),
                'purchase_order_id' => fn (Builder $query, string $ulid) => $query->whereIn('purchase_order_id', PurchaseOrder::query()->select('id')->where('ulid', $ulid)),
                'product_id' => fn (Builder $query, string $ulid) => $query->whereHas('lines', fn (Builder $l) => $l->whereIn('product_id', Product::query()->select('id')->where('ulid', $ulid))),
                'part_number' => fn (Builder $query, string $value) => $query->whereHas('lines', fn (Builder $l) => $this->productFilters()['part_number']($l, $value)),
                'date_from' => fn (Builder $query, string $value) => $query->where('received_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('received_date', '<=', $this->date($value)),
                'outstanding' => fn (Builder $query, string $value) => $value === '1'
                    ? $query->whereIn('status', [GoodsReceiptStatus::Draft->value, GoodsReceiptStatus::Submitted->value, GoodsReceiptStatus::Approved->value])
                    : null,
            ])
            ->sorts(['created_at' => 'created_at', 'received_date' => 'received_date', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return GoodsReceiptResource::collection($notes);
    }

    /**
     * Record a delivery against an approved purchase order (draft; no stock change).
     */
    public function store(SaveGoodsReceiptRequest $request, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        $user = $this->actor($request);
        $order = PurchaseOrder::query()
            ->where('organization_id', $user->organizationId())
            ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->where('ulid', (string) $request->validated('purchase_order_id'))
            ->first();
        if ($order === null) {
            throw ValidationException::withMessages(['purchase_order_id' => 'The selected purchase order does not exist.']);
        }
        $warehouse = $this->receivingWarehouse($request, $order);

        return $this->detail($action->create($user, $order, $warehouse, $request->validated()))->withMessage('Goods received note created.');
    }

    /**
     * Show a receipt with ordered, previously received, current, accepted and rejected quantities.
     */
    public function show(GoodsReceivedNote $goodsReceivedNote): GoodsReceiptResource
    {
        Gate::authorize('view', $goodsReceivedNote);

        return $this->detail($goodsReceivedNote);
    }

    /**
     * Change a draft receipt.
     */
    public function update(SaveGoodsReceiptRequest $request, GoodsReceivedNote $goodsReceivedNote, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        $warehouse = $this->receivingWarehouse($request, $goodsReceivedNote->order);

        return $this->detail($action->update($this->actor($request), $goodsReceivedNote, $warehouse, $request->validated()))->withMessage('Goods received note updated.');
    }

    public function submit(Request $request, GoodsReceivedNote $goodsReceivedNote, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        Gate::authorize('submit', $goodsReceivedNote);

        return $this->detail($action->submit($this->actor($request), $goodsReceivedNote))->withMessage('Goods received note submitted.');
    }

    /**
     * Approve (never the creator or the submitter).
     */
    public function approve(Request $request, GoodsReceivedNote $goodsReceivedNote, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        Gate::authorize('approve', $goodsReceivedNote);

        return $this->detail($action->approve($this->actor($request), $goodsReceivedNote))->withMessage('Goods received note approved.');
    }

    public function cancel(OptionalReasonRequest $request, GoodsReceivedNote $goodsReceivedNote, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        Gate::authorize('update', $goodsReceivedNote);

        return $this->detail($action->cancel($this->actor($request), $goodsReceivedNote, $request->reason()))->withMessage('Goods received note cancelled.');
    }

    /**
     * Post to stock: accepted quantities enter the warehouse through the stock ledger.
     */
    public function post(Request $request, GoodsReceivedNote $goodsReceivedNote, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        Gate::authorize('post', $goodsReceivedNote);

        return $this->detail($action->post($this->actor($request), $goodsReceivedNote))->withMessage('Goods received note posted to stock.');
    }

    /**
     * Reverse a posted receipt (reason required).
     */
    public function reverse(ReasonRequest $request, GoodsReceivedNote $goodsReceivedNote, ManageGoodsReceipts $action): GoodsReceiptResource
    {
        Gate::authorize('reverse', $goodsReceivedNote);

        return $this->detail($action->reverse($this->actor($request), $goodsReceivedNote, $request->reason()))->withMessage('Goods received note reversed.');
    }

    /**
     * Stock impact review: what posting would add per line, on top of the current balance.
     */
    public function stockImpact(GoodsReceivedNote $goodsReceivedNote): JsonResponse
    {
        Gate::authorize('view', $goodsReceivedNote);

        $rows = [];
        foreach ($goodsReceivedNote->lines()->with(['product', 'orderLine'])->get() as $line) {
            $onHand = (string) StockBalance::query()
                ->where('product_id', $line->product_id)
                ->where('warehouse_id', $goodsReceivedNote->warehouse_id)
                ->when($line->warehouse_location_id === null, fn ($q) => $q->whereNull('warehouse_location_id'), fn ($q) => $q->where('warehouse_location_id', $line->warehouse_location_id))
                ->value('quantity_on_hand');
            $onHand = $onHand === '' ? '0.0000' : $onHand;
            $accepted = $goodsReceivedNote->status === GoodsReceiptStatus::Posted ? '0.0000' : $line->quantity_accepted;
            $rows[] = [
                'purchase_order_line_id' => $line->orderLine->ulid,
                'product_id' => $line->product->ulid,
                'part_number' => $line->orderLine->part_number,
                'quantity_to_add' => $line->quantity_accepted,
                'quantity_not_stocked' => (string) BigDecimal::of($line->quantity_rejected)->plus($line->quantity_damaged)->plus($line->quantity_pending_inspection)->toScale(4),
                'on_hand_now' => $onHand,
                'on_hand_after' => (string) BigDecimal::of($onHand)->plus($accepted)->toScale(4),
            ];
        }

        return ApiResponse::message('Stock impact.', ['status' => $goodsReceivedNote->status->value, 'lines' => $rows]);
    }

    public function approvals(GoodsReceivedNote $goodsReceivedNote, StatusHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $goodsReceivedNote);

        return StatusHistoryResource::collection($history->for(DocumentKind::GoodsReceivedNote, $goodsReceivedNote));
    }

    public function history(Request $request, GoodsReceivedNote $goodsReceivedNote, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $goodsReceivedNote);

        return RecordHistoryResource::collection($trail->for($goodsReceivedNote, $request));
    }

    private function receivingWarehouse(SaveGoodsReceiptRequest $request, PurchaseOrder $order): Warehouse
    {
        $ulid = $request->validated('warehouse_id');

        return $ulid === null
            ? $this->warehouseInScope($this->actor($request), $order->warehouse()->value('ulid'), 'warehouse_id')
            : $this->warehouseInScope($this->actor($request), (string) $ulid, 'warehouse_id');
    }

    private function detail(GoodsReceivedNote $note): GoodsReceiptResource
    {
        $note->load(self::DETAIL)->loadCount('lines');
        $note->lines->each(fn ($line) => $line->setRelation('note', $note));

        return GoodsReceiptResource::make($note);
    }
}
