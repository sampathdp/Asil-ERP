<?php

namespace App\Modules\CustomerReturns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use App\Modules\CustomerReturns\Http\Requests\SaveReasonRequest;
use App\Modules\CustomerReturns\Http\Resources\ReturnReasonResource;
use App\Modules\CustomerReturns\Models\CustomerReturnReason;
use App\Modules\CustomerReturns\Services\ReturnReasons;
use App\Modules\Sales\Http\Controllers\Concerns\ResolvesSalesOrders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReturnReasonController extends Controller
{
    use ResolvesSalesOrders;

    /**
     * Return reasons. Anyone who can see or raise returns can list them; managing needs customer_return_reasons.manage.
     */
    public function index(Request $request, ReturnReasons $reasons): AnonymousResourceCollection
    {
        $user = $this->actor($request);
        if (! $user->can(P::VIEW) && ! $user->can(P::CREATE) && ! $user->can(P::REASONS_MANAGE)) {
            throw new AuthorizationException;
        }
        $reasons->ensureDefaults($user->organizationId());

        return ReturnReasonResource::collection(CustomerReturnReason::query()->where('organization_id', $user->organizationId())->orderBy('name')->get());
    }

    public function store(SaveReasonRequest $request, AuditLogger $audit): ReturnReasonResource
    {
        $user = $this->actor($request);
        $reason = new CustomerReturnReason(['code' => $request->validated('code'), 'name' => $request->validated('name'), 'is_active' => (bool) $request->validated('is_active', true)]);
        $reason->organization_id = $user->organizationId();
        $reason->save();
        $audit->record('customer_return_reason.created', 'customer_returns', $reason, [], ['code' => $reason->code]);

        return ReturnReasonResource::make($reason)->withMessage('Reason created.');
    }

    public function update(SaveReasonRequest $request, CustomerReturnReason $reason, AuditLogger $audit): ReturnReasonResource
    {
        $user = $this->actor($request);
        abort_if($reason->organization_id !== $user->organizationId(), 404);
        $reason->fill(['name' => $request->validated('name'), 'is_active' => (bool) $request->validated('is_active', $reason->is_active)])->save();
        $audit->recordUpdate('customer_return_reason.updated', 'customer_returns', $reason);

        return ReturnReasonResource::make($reason)->withMessage('Reason updated.');
    }
}
