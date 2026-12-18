<?php

namespace App\Modules\Products\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Products\Actions\SaveUnitOfMeasure;
use App\Modules\Products\Http\Requests\SaveUnitOfMeasureRequest;
use App\Modules\Products\Http\Resources\UnitOfMeasureResource;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class UnitOfMeasureController extends Controller
{
    /**
     * List units of measure (small fixed set, not paginated).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', UnitOfMeasure::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return UnitOfMeasureResource::collection(
            UnitOfMeasure::query()->where('organization_id', $user->organizationId())->orderBy('code')->get()
        );
    }

    /**
     * Create a unit of measure.
     */
    public function store(SaveUnitOfMeasureRequest $request, SaveUnitOfMeasure $action): UnitOfMeasureResource
    {
        Gate::authorize('create', UnitOfMeasure::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return UnitOfMeasureResource::make($action->create($user->organizationId(), $request->validated()))
            ->withMessage('Unit created.');
    }

    /**
     * Update a unit of measure.
     */
    public function update(SaveUnitOfMeasureRequest $request, UnitOfMeasure $unitOfMeasure, SaveUnitOfMeasure $action): UnitOfMeasureResource
    {
        Gate::authorize('update', $unitOfMeasure);

        return UnitOfMeasureResource::make($action->update($unitOfMeasure, $request->validated()))
            ->withMessage('Unit updated.');
    }
}
