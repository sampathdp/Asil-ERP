<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Actions\ManageStockTransfers;
use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Inventory\Http\Requests\ReceiveStockTransferRequest;
use App\Modules\Inventory\Http\Requests\SaveStockTransferLineRequest;
use App\Modules\Inventory\Http\Requests\SaveStockTransferRequest;
use App\Modules\Inventory\Http\Resources\StockTransferLineResource;
use App\Modules\Inventory\Http\Resources\StockTransferResource;
use App\Modules\Inventory\InventoryPermissions;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Inventory\Models\StockTransferLine;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class StockTransferController extends Controller
{
    use ResolvesInventoryRecords;

    private const DETAIL = [
        'sourceWarehouse', 'destinationWarehouse', 'creator:id,ulid,name', 'approver:id,ulid,name',
        'dispatcher:id,ulid,name', 'closer:id,ulid,name',
        'dispatchPosting:id,ulid,reference_number', 'lossPosting:id,ulid,reference_number',
        'lines.product.unit', 'lines.sourceLocation', 'lines.destinationLocation',
        'receipts.receiver:id,ulid,name', 'receipts.posting:id,ulid', 'receipts.lines.line:id,ulid',
    ];

    /**
     * List warehouse transfers (both directions for the user's warehouses).
     *
     * Search: number. Filters: status, source_warehouse_id,
     * destination_warehouse_id, warehouse_id (either side), date_from, date_to.
     * Sort: created_at, transaction_date, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', StockTransfer::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $transfers = ListQuery::for(
            StockTransfer::query()
                ->where('organization_id', $user->organizationId())
                ->where(fn (Builder $query) => $query
                    ->whereIn('source_warehouse_id', InventoryScope::warehouseIds($user))
                    ->orWhereIn('destination_warehouse_id', InventoryScope::warehouseIds($user)))
                ->with(['sourceWarehouse', 'destinationWarehouse', 'creator:id,ulid,name'])
                ->withCount('lines'),
            $request,
        )
            ->searchable(['number'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(StockTransferStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'source_warehouse_id' => $this->warehouseFilter('source_warehouse_id'),
                'destination_warehouse_id' => $this->warehouseFilter('destination_warehouse_id'),
                'warehouse_id' => function (Builder $query, string $ulid): void {
                    $ids = Warehouse::query()->select('id')->where('ulid', $ulid);
                    $query->where(fn (Builder $query) => $query->whereIn('source_warehouse_id', $ids)->orWhereIn('destination_warehouse_id', $ids));
                },
                'date_from' => fn (Builder $query, string $value) => $query->where('transaction_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('transaction_date', '<=', $this->date($value)),
            ])
            ->sorts(['created_at' => 'created_at', 'transaction_date' => 'transaction_date', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return StockTransferResource::collection($transfers);
    }

    /**
     * Start a draft transfer. The source warehouse must be in the user's scope.
     */
    public function store(SaveStockTransferRequest $request, ManageStockTransfers $action): StockTransferResource
    {
        $user = $this->actor($request);
        if (! $user->can(InventoryPermissions::TRANSFERS_CREATE)) {
            throw new AuthorizationException;
        }
        $source = $this->warehouseInScope($user, (string) $request->validated('source_warehouse_id'), 'source_warehouse_id');
        $destination = $this->warehouseOfOrganization($user, (string) $request->validated('destination_warehouse_id'), 'destination_warehouse_id');

        $transfer = $action->create($user, $source, $destination, (string) $request->validated('transaction_date'), $request->validated('notes'));

        return $this->detail($transfer)->withMessage('Transfer created.');
    }

    /**
     * Show a transfer with lines and receipts.
     */
    public function show(StockTransfer $stockTransfer): StockTransferResource
    {
        Gate::authorize('view', $stockTransfer);

        return $this->detail($stockTransfer);
    }

    /**
     * Change the date or notes of a draft or rejected transfer.
     */
    public function update(SaveStockTransferRequest $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        $transfer = $action->update($stockTransfer, (string) $request->validated('transaction_date'), $request->validated('notes'));

        return $this->detail($transfer)->withMessage('Transfer updated.');
    }

    /**
     * Add a line to a draft or rejected transfer.
     */
    public function storeLine(SaveStockTransferLineRequest $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferLineResource
    {
        $line = $action->addLine($stockTransfer, $request->validated());

        return StockTransferLineResource::make($line->load(['product.unit', 'sourceLocation', 'destinationLocation']))->withMessage('Line added.');
    }

    /**
     * Change a line of a draft or rejected transfer.
     */
    public function updateLine(SaveStockTransferLineRequest $request, StockTransfer $stockTransfer, StockTransferLine $line, ManageStockTransfers $action): StockTransferLineResource
    {
        $line = $action->updateLine($stockTransfer, $line, $request->validated());

        return StockTransferLineResource::make($line->load(['product.unit', 'sourceLocation', 'destinationLocation']))->withMessage('Line updated.');
    }

    /**
     * Remove a line from a draft or rejected transfer.
     */
    public function destroyLine(StockTransfer $stockTransfer, StockTransferLine $line, ManageStockTransfers $action): JsonResponse
    {
        Gate::authorize('prepare', $stockTransfer);
        $action->removeLine($stockTransfer, $line);

        return ApiResponse::message('Line removed.');
    }

    /**
     * Submit for approval.
     */
    public function submit(Request $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        Gate::authorize('prepare', $stockTransfer);

        return $this->detail($action->submit($this->actor($request), $stockTransfer))->withMessage('Transfer submitted for approval.');
    }

    /**
     * Cancel a transfer that has not been dispatched (optional reason).
     */
    public function cancel(OptionalReasonRequest $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        Gate::authorize('prepare', $stockTransfer);

        return $this->detail($action->cancel($this->actor($request), $stockTransfer, $request->reason()))->withMessage('Transfer cancelled.');
    }

    /**
     * Approve a submitted transfer (nothing moves until dispatch).
     */
    public function approve(Request $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        Gate::authorize('approve', $stockTransfer);

        return $this->detail($action->approve($this->actor($request), $stockTransfer))->withMessage('Transfer approved.');
    }

    /**
     * Reject a submitted transfer (reason required).
     */
    public function reject(ReasonRequest $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        Gate::authorize('approve', $stockTransfer);

        return $this->detail($action->reject($this->actor($request), $stockTransfer, $request->reason()))->withMessage('Transfer rejected.');
    }

    /**
     * Dispatch the full approved quantities from the source warehouse.
     */
    public function dispatchTransfer(Request $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        Gate::authorize('dispatch', $stockTransfer);

        return $this->detail($action->dispatch($this->actor($request), $stockTransfer))->withMessage('Transfer dispatched.');
    }

    /**
     * Confirm receipt of (part of) the outstanding quantities at the destination.
     */
    public function receive(ReceiveStockTransferRequest $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        $action->receive($this->actor($request), $stockTransfer, $request->receivedLines(), $request->validated('notes'));

        return $this->detail($stockTransfer->refresh())->withMessage('Receipt recorded.');
    }

    /**
     * Close a dispatched transfer with outstanding quantities; the shortage is written off (reason required).
     */
    public function closeShort(ReasonRequest $request, StockTransfer $stockTransfer, ManageStockTransfers $action): StockTransferResource
    {
        Gate::authorize('closeShort', $stockTransfer);

        return $this->detail($action->closeShort($this->actor($request), $stockTransfer, $request->reason()))->withMessage('Transfer closed short.');
    }

    /**
     * Change history (newest first).
     */
    public function history(Request $request, StockTransfer $stockTransfer, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $stockTransfer);

        return RecordHistoryResource::collection($trail->for($stockTransfer, $request));
    }

    private function detail(StockTransfer $transfer): StockTransferResource
    {
        return StockTransferResource::make($transfer->load(self::DETAIL)->loadCount('lines'));
    }

    private function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }
}
