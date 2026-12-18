<?php

namespace App\Modules\Warehouses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Organization\Models\Branch;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Warehouses\Actions\SaveWarehouse;
use App\Modules\Warehouses\Http\Requests\SaveWarehouseRequest;
use App\Modules\Warehouses\Http\Resources\WarehouseResource;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class WarehouseController extends Controller
{
    /**
     * List warehouses.
     *
     * Search: code, name, city. Filters: filter[is_active] (1/0), filter[branch_id] (public id).
     * Sort: name, code, created_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Warehouse::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $warehouses = ListQuery::for(Warehouse::query()->where('organization_id', $user->organizationId())->with('branch'), $request)
            ->searchable(['code', 'name', 'city'])
            ->filters([
                'is_active' => 'is_active',
                'branch_id' => fn (Builder $query, string $ulid) => $query->whereIn('branch_id', Branch::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['name' => 'name', 'code' => 'code', 'created_at' => 'created_at'], ['name'])
            ->paginate();

        return WarehouseResource::collection($warehouses);
    }

    /**
     * Create a warehouse.
     */
    public function store(SaveWarehouseRequest $request, SaveWarehouse $action): WarehouseResource
    {
        Gate::authorize('create', Warehouse::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return WarehouseResource::make($action->create($user->organizationId(), $request->validated())->load('branch'))
            ->withMessage('Warehouse created.');
    }

    /**
     * Show a warehouse.
     */
    public function show(Warehouse $warehouse): WarehouseResource
    {
        Gate::authorize('view', $warehouse);

        return WarehouseResource::make($warehouse->load('branch'));
    }

    /**
     * Update a warehouse.
     */
    public function update(SaveWarehouseRequest $request, Warehouse $warehouse, SaveWarehouse $action): WarehouseResource
    {
        Gate::authorize('update', $warehouse);

        return WarehouseResource::make($action->update($warehouse, $request->validated())->load('branch'))
            ->withMessage('Warehouse updated.');
    }

    /**
     * Deactivate a warehouse.
     */
    public function deactivate(Warehouse $warehouse, SaveWarehouse $action): WarehouseResource
    {
        Gate::authorize('changeStatus', $warehouse);

        return WarehouseResource::make($action->setActive($warehouse, false)->load('branch'))->withMessage('Warehouse deactivated.');
    }

    /**
     * Re-activate a warehouse.
     */
    public function activate(Warehouse $warehouse, SaveWarehouse $action): WarehouseResource
    {
        Gate::authorize('changeStatus', $warehouse);

        return WarehouseResource::make($action->setActive($warehouse, true)->load('branch'))->withMessage('Warehouse activated.');
    }

    /**
     * Change history of a warehouse (newest first).
     */
    public function history(Request $request, Warehouse $warehouse, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $warehouse);

        return RecordHistoryResource::collection($trail->for($warehouse, $request));
    }
}
