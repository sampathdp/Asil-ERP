<?php

namespace App\Modules\Warehouses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Warehouses\Actions\PrepareOpeningStock;
use App\Modules\Warehouses\Http\Requests\SaveOpeningStockBatchRequest;
use App\Modules\Warehouses\Http\Requests\SaveOpeningStockLineRequest;
use App\Modules\Warehouses\Http\Resources\OpeningStockBatchResource;
use App\Modules\Warehouses\Http\Resources\OpeningStockLineResource;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\OpeningStockLine;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class OpeningStockController extends Controller
{
    private const DETAIL = ['warehouse', 'preparer:id,ulid,name', 'submitter:id,ulid,name', 'poster:id,ulid,name', 'reverser:id,ulid,name', 'lines.product.unit', 'lines.location'];

    /**
     * List opening stock batches.
     *
     * Filters: filter[warehouse_id] (public id), filter[status]. Sort: created_at, as_of_date.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', OpeningStockBatch::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $batches = ListQuery::for(
            OpeningStockBatch::query()->where('organization_id', $user->organizationId())
                ->with(['warehouse', 'preparer:id,ulid,name', 'submitter:id,ulid,name'])->withCount('lines'),
            $request,
        )
            ->filters([
                'status' => 'status',
                'warehouse_id' => fn (Builder $query, string $ulid) => $query->whereIn('warehouse_id', Warehouse::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['created_at' => 'created_at', 'as_of_date' => 'as_of_date'], ['-created_at'])
            ->paginate();

        return OpeningStockBatchResource::collection($batches);
    }

    /**
     * Start a draft opening stock batch for a warehouse.
     */
    public function store(SaveOpeningStockBatchRequest $request, PrepareOpeningStock $action): OpeningStockBatchResource
    {
        /** @var OrganizationMember $user */
        $user = $request->user();
        $warehouse = Warehouse::query()
            ->where('organization_id', $user->organizationId())
            ->where('ulid', (string) $request->validated('warehouse_id'))
            ->firstOrFail();
        Gate::authorize('prepareOpeningStock', $warehouse);

        $batch = $action->createBatch($user, $warehouse, (string) $request->validated('as_of_date'), $request->validated('notes'));

        return OpeningStockBatchResource::make($batch->load(self::DETAIL)->loadCount('lines'))->withMessage('Opening stock batch created.');
    }

    /**
     * Show a batch with its lines.
     */
    public function show(OpeningStockBatch $openingStockBatch): OpeningStockBatchResource
    {
        Gate::authorize('view', $openingStockBatch);

        return OpeningStockBatchResource::make($openingStockBatch->load(self::DETAIL)->loadCount('lines'));
    }

    /**
     * Update a draft batch header.
     */
    public function update(SaveOpeningStockBatchRequest $request, OpeningStockBatch $openingStockBatch, PrepareOpeningStock $action): OpeningStockBatchResource
    {
        Gate::authorize('prepare', $openingStockBatch);

        $batch = $action->updateBatch($openingStockBatch, (string) $request->validated('as_of_date'), $request->validated('notes'));

        return OpeningStockBatchResource::make($batch->load(self::DETAIL)->loadCount('lines'))->withMessage('Opening stock batch updated.');
    }

    /**
     * Add a line to a draft batch.
     */
    public function storeLine(SaveOpeningStockLineRequest $request, OpeningStockBatch $openingStockBatch, PrepareOpeningStock $action): OpeningStockLineResource
    {
        Gate::authorize('prepare', $openingStockBatch);

        $line = $action->addLine($openingStockBatch, $request->validated());

        return OpeningStockLineResource::make($line->load(['product.unit', 'location']))->withMessage('Line added.');
    }

    /**
     * Change a line of a draft batch.
     */
    public function updateLine(SaveOpeningStockLineRequest $request, OpeningStockBatch $openingStockBatch, OpeningStockLine $line, PrepareOpeningStock $action): OpeningStockLineResource
    {
        Gate::authorize('prepare', $openingStockBatch);

        $line = $action->updateLine($openingStockBatch, $line, $request->validated());

        return OpeningStockLineResource::make($line->load(['product.unit', 'location']))->withMessage('Line updated.');
    }

    /**
     * Remove a line from a draft batch.
     */
    public function destroyLine(OpeningStockBatch $openingStockBatch, OpeningStockLine $line, PrepareOpeningStock $action): JsonResponse
    {
        Gate::authorize('prepare', $openingStockBatch);

        $action->removeLine($openingStockBatch, $line);

        return ApiResponse::message('Line removed.');
    }

    /**
     * Submit a draft batch for posting (locks it).
     */
    public function submit(Request $request, OpeningStockBatch $openingStockBatch, PrepareOpeningStock $action): OpeningStockBatchResource
    {
        Gate::authorize('prepare', $openingStockBatch);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return OpeningStockBatchResource::make($action->submit($user, $openingStockBatch)->load(self::DETAIL)->loadCount('lines'))
            ->withMessage('Opening stock batch submitted.');
    }

    /**
     * Reopen a submitted batch for corrections (reason required).
     */
    public function reopen(ReasonRequest $request, OpeningStockBatch $openingStockBatch, PrepareOpeningStock $action): OpeningStockBatchResource
    {
        Gate::authorize('review', $openingStockBatch);

        return OpeningStockBatchResource::make($action->reopen($openingStockBatch, $request->reason())->load(self::DETAIL)->loadCount('lines'))
            ->withMessage('Opening stock batch reopened.');
    }

    /**
     * Change history of a batch, including line changes (newest first).
     */
    public function history(Request $request, OpeningStockBatch $openingStockBatch, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $openingStockBatch);

        return RecordHistoryResource::collection($trail->for($openingStockBatch, $request));
    }
}
