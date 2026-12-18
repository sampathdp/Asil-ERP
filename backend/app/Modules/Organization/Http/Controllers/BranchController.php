<?php

namespace App\Modules\Organization\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Actions\SaveBranch;
use App\Modules\Organization\Data\BranchData;
use App\Modules\Organization\Http\Requests\SaveBranchRequest;
use App\Modules\Organization\Http\Resources\BranchResource;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class BranchController extends Controller
{
    /**
     * List branches of the current organization.
     *
     * Filters: filter[type], filter[is_active] (1/0). Sort: name, code, created_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Branch::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $branches = ListQuery::for(Branch::query()->where('organization_id', $user->organizationId()), $request)
            ->searchable(['code', 'name', 'city'])
            ->filters(['type' => 'type', 'is_active' => 'is_active'])
            ->sorts(['name' => 'name', 'code' => 'code', 'created_at' => 'created_at'], ['name'])
            ->paginate();

        return BranchResource::collection($branches);
    }

    /**
     * Create a branch.
     */
    public function store(SaveBranchRequest $request, SaveBranch $action): BranchResource
    {
        Gate::authorize('create', Branch::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $organization = Organization::query()->findOrFail($user->organizationId());

        $branch = $action->create($organization, BranchData::fromValidated($request->validated()));

        return BranchResource::make($branch)->withMessage('Branch created.');
    }

    /**
     * Show a branch.
     */
    public function show(Branch $branch): BranchResource
    {
        Gate::authorize('view', $branch);

        return BranchResource::make($branch);
    }

    /**
     * Update (or activate / deactivate) a branch.
     */
    public function update(SaveBranchRequest $request, Branch $branch, SaveBranch $action): BranchResource
    {
        Gate::authorize('update', $branch);

        $branch = $action->update($branch, BranchData::fromValidated($request->validated()));

        return BranchResource::make($branch)->withMessage('Branch updated.');
    }
}
