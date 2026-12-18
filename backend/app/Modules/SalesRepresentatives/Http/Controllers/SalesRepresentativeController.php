<?php

namespace App\Modules\SalesRepresentatives\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\SalesRepresentatives\Actions\ChangeSalesRepresentativeStatus;
use App\Modules\SalesRepresentatives\Actions\SaveSalesRepresentative;
use App\Modules\SalesRepresentatives\Data\SalesRepresentativeData;
use App\Modules\SalesRepresentatives\Http\Requests\SaveSalesRepresentativeRequest;
use App\Modules\SalesRepresentatives\Http\Resources\SalesRepresentativeResource;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SalesRepresentativeController extends Controller
{
    private const RELATIONS = ['user:id,ulid,name', 'nicDocument', 'approver:id,ulid,name'];

    /**
     * List sales representatives.
     *
     * Search: code, name, NIC, phone, email. Filters: filter[status], filter[district].
     * Sort: name, code, created_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SalesRepresentative::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $reps = ListQuery::for(
            SalesRepresentative::query()->where('organization_id', $user->organizationId())->with('user:id,ulid,name'),
            $request,
        )
            ->searchable(['code', 'name', 'nic_number', 'phone', 'email'])
            ->filters(['status' => 'status', 'district' => 'district'])
            ->sorts(['name' => 'name', 'code' => 'code', 'created_at' => 'created_at'], ['name'])
            ->paginate();

        return SalesRepresentativeResource::collection($reps);
    }

    /**
     * Register a sales representative (starts pending approval).
     */
    public function store(SaveSalesRepresentativeRequest $request, SaveSalesRepresentative $action): SalesRepresentativeResource
    {
        Gate::authorize('create', SalesRepresentative::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $rep = $action->create($user, SalesRepresentativeData::fromValidated($request->validated()));

        return SalesRepresentativeResource::make($rep->load(self::RELATIONS))->withMessage('Sales representative registered.');
    }

    /**
     * Show a sales representative.
     */
    public function show(SalesRepresentative $salesRepresentative): SalesRepresentativeResource
    {
        Gate::authorize('view', $salesRepresentative);

        return SalesRepresentativeResource::make($salesRepresentative->load(self::RELATIONS));
    }

    /**
     * Update a sales representative's details.
     */
    public function update(SaveSalesRepresentativeRequest $request, SalesRepresentative $salesRepresentative, SaveSalesRepresentative $action): SalesRepresentativeResource
    {
        Gate::authorize('update', $salesRepresentative);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $rep = $action->update($user, $salesRepresentative, SalesRepresentativeData::fromValidated($request->validated()));

        return SalesRepresentativeResource::make($rep->load(self::RELATIONS))->withMessage('Sales representative updated.');
    }

    /**
     * Approve a pending registration.
     */
    public function approve(Request $request, SalesRepresentative $salesRepresentative, ChangeSalesRepresentativeStatus $action): SalesRepresentativeResource
    {
        Gate::authorize('approve', $salesRepresentative);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return SalesRepresentativeResource::make($action->approve($salesRepresentative, $user)->load(self::RELATIONS))
            ->withMessage('Sales representative approved.');
    }

    /**
     * Reject a pending registration (reason required).
     */
    public function reject(ReasonRequest $request, SalesRepresentative $salesRepresentative, ChangeSalesRepresentativeStatus $action): SalesRepresentativeResource
    {
        Gate::authorize('approve', $salesRepresentative);

        return SalesRepresentativeResource::make($action->reject($salesRepresentative, $request->reason())->load(self::RELATIONS))
            ->withMessage('Sales representative rejected.');
    }

    /**
     * Send a corrected, rejected registration back for approval.
     */
    public function resubmit(SalesRepresentative $salesRepresentative, ChangeSalesRepresentativeStatus $action): SalesRepresentativeResource
    {
        Gate::authorize('update', $salesRepresentative);

        return SalesRepresentativeResource::make($action->resubmit($salesRepresentative)->load(self::RELATIONS))
            ->withMessage('Sales representative resubmitted for approval.');
    }

    /**
     * Deactivate an active representative (reason required).
     */
    public function deactivate(ReasonRequest $request, SalesRepresentative $salesRepresentative, ChangeSalesRepresentativeStatus $action): SalesRepresentativeResource
    {
        Gate::authorize('changeStatus', $salesRepresentative);

        return SalesRepresentativeResource::make($action->deactivate($salesRepresentative, $request->reason())->load(self::RELATIONS))
            ->withMessage('Sales representative deactivated.');
    }

    /**
     * Re-activate an inactive representative.
     */
    public function activate(SalesRepresentative $salesRepresentative, ChangeSalesRepresentativeStatus $action): SalesRepresentativeResource
    {
        Gate::authorize('changeStatus', $salesRepresentative);

        return SalesRepresentativeResource::make($action->activate($salesRepresentative)->load(self::RELATIONS))
            ->withMessage('Sales representative activated.');
    }

    /**
     * Change history of a representative (newest first).
     */
    public function history(Request $request, SalesRepresentative $salesRepresentative, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesRepresentative);

        return RecordHistoryResource::collection($trail->for($salesRepresentative, $request));
    }
}
