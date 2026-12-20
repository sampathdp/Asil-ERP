<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Http\Controllers\ResolvesInventoryRecords;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Actions\ManageSalesQuotations;
use App\Modules\Sales\Enums\QuotationStatus;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Http\Requests\SaveSalesQuotationRequest;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Http\Resources\SalesOrderResource;
use App\Modules\Sales\Http\Resources\SalesQuotationResource;
use App\Modules\Sales\Models\SalesQuotation;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SalesQuotationController extends Controller
{
    use ResolvesInventoryRecords;

    private const DETAIL = ['customer:id,ulid', 'representative', 'warehouse', 'order', 'items.product:id,ulid'];

    /**
     * List quotations (own customers only unless sales_orders.view_all).
     *
     * Search: number, customer name or code. Filters: status, customer_id, warehouse_id, date_from, date_to,
     * expiring_before (valid_until on or before the date). Sort: created_at, quotation_date, valid_until, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SalesQuotation::class);
        $user = $this->actor($request);

        $rows = ListQuery::for(
            SalesScope::documents($user, SalesQuotation::query())
                ->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['customer:id,ulid', 'representative', 'warehouse'])->withCount('items'),
            $request,
        )
            ->searchable(['number', 'customer_name', 'customer_code'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(QuotationStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'customer_id' => fn (Builder $query, string $ulid) => $query->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $ulid)),
                'warehouse_id' => $this->warehouseFilter(),
                'date_from' => fn (Builder $query, string $value) => $query->where('quotation_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('quotation_date', '<=', $this->date($value)),
                'expiring_before' => fn (Builder $query, string $value) => $query->where('valid_until', '<=', $this->date($value)),
            ])
            ->sorts(['created_at' => 'created_at', 'quotation_date' => 'quotation_date', 'valid_until' => 'valid_until', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return SalesQuotationResource::collection($rows);
    }

    public function store(SaveSalesQuotationRequest $request, ManageSalesQuotations $action): SalesQuotationResource
    {
        $user = $this->actor($request);

        return $this->detail($action->create($user, $this->customer($user, (string) $request->validated('customer_id')), $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id'), $request->validated()))->withMessage('Quotation created.');
    }

    public function show(SalesQuotation $salesQuotation): SalesQuotationResource
    {
        Gate::authorize('view', $salesQuotation);

        return $this->detail($salesQuotation);
    }

    /**
     * Change a draft quotation.
     */
    public function update(SaveSalesQuotationRequest $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        $user = $this->actor($request);

        return $this->detail($action->update($user, $salesQuotation, $this->customer($user, (string) $request->validated('customer_id')), $this->warehouseInScope($user, (string) $request->validated('warehouse_id'), 'warehouse_id'), $request->validated()))->withMessage('Quotation updated.');
    }

    public function submit(Request $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('submit', $salesQuotation);

        return $this->detail($action->submit($this->actor($request), $salesQuotation))->withMessage('Quotation submitted.');
    }

    /**
     * Approve (never the creator or the submitter).
     */
    public function approve(Request $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('approve', $salesQuotation);

        return $this->detail($action->approve($this->actor($request), $salesQuotation))->withMessage('Quotation approved.');
    }

    public function reject(ReasonRequest $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('reject', $salesQuotation);

        return $this->detail($action->reject($this->actor($request), $salesQuotation, $request->reason()))->withMessage('Quotation rejected.');
    }

    public function cancel(ReasonRequest $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('cancel', $salesQuotation);

        return $this->detail($action->cancel($this->actor($request), $salesQuotation, $request->reason()))->withMessage('Quotation cancelled.');
    }

    /**
     * Mark as sent to the customer.
     */
    public function send(Request $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('update', $salesQuotation);

        return $this->detail($action->send($this->actor($request), $salesQuotation))->withMessage('Quotation marked as sent.');
    }

    /**
     * Record the customer's acceptance.
     */
    public function accept(Request $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('update', $salesQuotation);

        return $this->detail($action->accept($this->actor($request), $salesQuotation))->withMessage('Quotation accepted.');
    }

    /**
     * Expire a quotation whose validity has ended.
     */
    public function expire(Request $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('update', $salesQuotation);

        return $this->detail($action->expire($this->actor($request), $salesQuotation))->withMessage('Quotation expired.');
    }

    /**
     * Revise an approved or sent quotation: back to draft, the old version is kept as a revision.
     */
    public function revise(ReasonRequest $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): SalesQuotationResource
    {
        Gate::authorize('update', $salesQuotation);

        return $this->detail($action->revise($this->actor($request), $salesQuotation, $request->reason()))->withMessage('Quotation reopened as a new revision.');
    }

    /**
     * Convert an accepted quotation to a draft sales order with the quoted prices.
     * Idempotent: converting again returns the same order (200 instead of 201).
     */
    public function convert(Request $request, SalesQuotation $salesQuotation, ManageSalesQuotations $action): JsonResponse
    {
        Gate::authorize('convert', $salesQuotation);
        [$order, $created] = $action->convert($this->actor($request), $salesQuotation);
        $order->load(['customer:id,ulid', 'representative', 'warehouse', 'creator:id,ulid,name', 'approver:id,ulid,name', 'items.product:id,ulid'])->loadCount('items');

        return SalesOrderResource::make($order)->withMessage($created ? 'Sales order created from quotation.' : 'Quotation was already converted.')->response()->setStatusCode($created ? 201 : 200);
    }

    public function approvals(SalesQuotation $salesQuotation, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesQuotation);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::Quotation, $salesQuotation));
    }

    public function history(Request $request, SalesQuotation $salesQuotation, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesQuotation);

        return RecordHistoryResource::collection($trail->for($salesQuotation, $request));
    }

    private function actor(Request $request): OrganizationMember
    {
        /** @var OrganizationMember $user */
        $user = $request->user();

        return $user;
    }

    private function customer(OrganizationMember $user, string $ulid): Customer
    {
        $customer = SalesScope::customers($user, Customer::query())->where('ulid', $ulid)->first();
        if ($customer === null) {
            throw ValidationException::withMessages(['customer_id' => 'The selected customer does not exist or is not assigned to you.']);
        }

        return $customer;
    }

    private function detail(SalesQuotation $quotation): SalesQuotationResource
    {
        return SalesQuotationResource::make($quotation->load(self::DETAIL)->loadCount('items'));
    }
}
