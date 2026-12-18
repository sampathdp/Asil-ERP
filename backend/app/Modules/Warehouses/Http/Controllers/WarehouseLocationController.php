<?php

namespace App\Modules\Warehouses\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Warehouses\Actions\SaveWarehouseLocation;
use App\Modules\Warehouses\Http\Requests\SaveWarehouseLocationRequest;
use App\Modules\Warehouses\Http\Resources\WarehouseLocationResource;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class WarehouseLocationController extends Controller
{
    /**
     * All stock locations of a warehouse (flat list ordered by code; build the
     * tree from parent_id). Not paginated.
     */
    public function index(Warehouse $warehouse): AnonymousResourceCollection
    {
        Gate::authorize('view', $warehouse);

        return WarehouseLocationResource::collection(
            $warehouse->locations()->with('parent:id,ulid')->orderBy('code')->get()
        );
    }

    /**
     * Create a stock location.
     */
    public function store(SaveWarehouseLocationRequest $request, Warehouse $warehouse, SaveWarehouseLocation $action): WarehouseLocationResource
    {
        Gate::authorize('manageLocations', $warehouse);

        return WarehouseLocationResource::make($action->create($warehouse, $request->validated())->load('parent:id,ulid'))
            ->withMessage('Location created.');
    }

    /**
     * Update a stock location.
     */
    public function update(SaveWarehouseLocationRequest $request, Warehouse $warehouse, WarehouseLocation $location, SaveWarehouseLocation $action): WarehouseLocationResource
    {
        Gate::authorize('manageLocations', $warehouse);

        return WarehouseLocationResource::make($action->update($location, $request->validated())->load('parent:id,ulid'))
            ->withMessage('Location updated.');
    }
}
