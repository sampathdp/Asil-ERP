<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Customers\Actions\ChangeCustomerCreditTerms;
use App\Modules\Customers\Actions\ChangeCustomerStatus;
use App\Modules\Customers\Actions\ReassignCustomer;
use App\Modules\Customers\Actions\SaveCustomer;
use App\Modules\Customers\Data\CustomerData;
use App\Modules\Customers\Http\Requests\ChangeCreditTermsRequest;
use App\Modules\Customers\Http\Requests\ReassignCustomerRequest;
use App\Modules\Customers\Http\Requests\SaveCustomerRequest;
use App\Modules\Customers\Http\Resources\CustomerAssignmentResource;
use App\Modules\Customers\Http\Resources\CustomerResource;
use App\Modules\Customers\Models\Customer;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    private const RELATIONS = ['salesRepresentative', 'brDocument', 'ownerNicDocument', 'approver:id,ulid,name'];

    /**
     * List customers.
     *
     * Search: code, shop name, owner name, phone, BR number. Filters: filter[status],
     * filter[sales_representative_id] (public id, or "none" for unassigned), filter[district],
     * filter[city]. Sort: shop_name, code, created_at.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Customer::class);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $customers = ListQuery::for(
            Customer::query()->where('organization_id', $user->organizationId())->with('salesRepresentative'),
            $request,
        )
            ->searchable(['code', 'shop_name', 'owner_name', 'phone', 'br_number'])
            ->filters([
                'status' => 'status',
                'district' => 'district',
                'city' => 'city',
                'sales_representative_id' => fn (Builder $query, string $ulid) => $ulid === 'none'
                    ? $query->whereNull('sales_representative_id')
                    : $query->whereIn('sales_representative_id', SalesRepresentative::query()->select('id')->where('ulid', $ulid)),
            ])
            ->sorts(['shop_name' => 'shop_name', 'code' => 'code', 'created_at' => 'created_at'], ['shop_name'])
            ->paginate();

        return CustomerResource::collection($customers);
    }

    /**
     * Register a customer (starts pending approval).
     */
    public function store(SaveCustomerRequest $request, SaveCustomer $action): CustomerResource
    {
        Gate::authorize('create', Customer::class);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $validated = $request->validated();

        $customer = $action->create(
            $user,
            CustomerData::fromValidated($validated),
            $validated['sales_representative_id'] ?? null,
            $validated['credit_limit'] ?? null,
            isset($validated['credit_period_days']) ? (int) $validated['credit_period_days'] : null,
        );

        return CustomerResource::make($customer->load(self::RELATIONS))->withMessage('Customer registered.');
    }

    /**
     * Show a customer.
     */
    public function show(Customer $customer): CustomerResource
    {
        Gate::authorize('view', $customer);

        return CustomerResource::make($customer->load(self::RELATIONS));
    }

    /**
     * Update a customer's profile. Approved customers need customers.update_approved.
     */
    public function update(SaveCustomerRequest $request, Customer $customer, SaveCustomer $action): CustomerResource
    {
        Gate::authorize('update', $customer);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $customer = $action->update($user, $customer, CustomerData::fromValidated($request->validated()));

        return CustomerResource::make($customer->load(self::RELATIONS))->withMessage('Customer updated.');
    }

    /**
     * Approve a pending registration.
     */
    public function approve(Request $request, Customer $customer, ChangeCustomerStatus $action): CustomerResource
    {
        Gate::authorize('approve', $customer);

        /** @var OrganizationMember $user */
        $user = $request->user();

        return CustomerResource::make($action->approve($customer, $user)->load(self::RELATIONS))->withMessage('Customer approved.');
    }

    /**
     * Reject a pending registration (reason required).
     */
    public function reject(ReasonRequest $request, Customer $customer, ChangeCustomerStatus $action): CustomerResource
    {
        Gate::authorize('approve', $customer);

        return CustomerResource::make($action->reject($customer, $request->reason())->load(self::RELATIONS))->withMessage('Customer rejected.');
    }

    /**
     * Send a corrected, rejected registration back for approval.
     */
    public function resubmit(Customer $customer, ChangeCustomerStatus $action): CustomerResource
    {
        Gate::authorize('resubmit', $customer);

        return CustomerResource::make($action->resubmit($customer)->load(self::RELATIONS))->withMessage('Customer resubmitted for approval.');
    }

    /**
     * Deactivate an active customer (reason required).
     */
    public function deactivate(ReasonRequest $request, Customer $customer, ChangeCustomerStatus $action): CustomerResource
    {
        Gate::authorize('changeStatus', $customer);

        return CustomerResource::make($action->deactivate($customer, $request->reason())->load(self::RELATIONS))->withMessage('Customer deactivated.');
    }

    /**
     * Re-activate an inactive customer.
     */
    public function activate(Customer $customer, ChangeCustomerStatus $action): CustomerResource
    {
        Gate::authorize('changeStatus', $customer);

        return CustomerResource::make($action->activate($customer)->load(self::RELATIONS))->withMessage('Customer activated.');
    }

    /**
     * Assign the customer to another sales representative (reason required).
     */
    public function reassign(ReassignCustomerRequest $request, Customer $customer, ReassignCustomer $action): CustomerResource
    {
        Gate::authorize('reassign', $customer);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $customer = $action->handle($user, $customer, $request->validated('sales_representative_id'), trim((string) $request->validated('reason')));

        return CustomerResource::make($customer->load(self::RELATIONS))->withMessage('Sales representative reassigned.');
    }

    /**
     * Change the credit limit and credit period (reason required).
     */
    public function creditTerms(ChangeCreditTermsRequest $request, Customer $customer, ChangeCustomerCreditTerms $action): CustomerResource
    {
        Gate::authorize('manageCredit', $customer);

        $customer = $action->handle(
            $customer,
            (string) $request->validated('credit_limit'),
            (int) $request->validated('credit_period_days'),
            trim((string) $request->validated('reason')),
        );

        return CustomerResource::make($customer->load(self::RELATIONS))->withMessage('Credit terms updated.');
    }

    /**
     * Sales representative assignment history (newest first).
     */
    public function assignments(Request $request, Customer $customer): AnonymousResourceCollection
    {
        Gate::authorize('view', $customer);

        $assignments = ListQuery::for(
            $customer->assignments()->getQuery()->with(['fromRepresentative', 'toRepresentative', 'assigner:id,ulid,name']),
            $request,
        )->sorts(['created_at' => 'created_at'], ['-created_at'])->paginate();

        return CustomerAssignmentResource::collection($assignments);
    }

    /**
     * Change history of a customer (newest first).
     */
    public function history(Request $request, Customer $customer, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $customer);

        return RecordHistoryResource::collection($trail->for($customer, $request));
    }
}
