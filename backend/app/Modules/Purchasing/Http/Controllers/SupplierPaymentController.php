<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Purchasing\Actions\ManageSupplierPayments;
use App\Modules\Purchasing\Enums\ChequeStatus;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\PaymentMethod;
use App\Modules\Purchasing\Enums\SupplierPaymentStatus;
use App\Modules\Purchasing\Http\Controllers\Concerns\ResolvesPurchasingRecords;
use App\Modules\Purchasing\Http\Requests\AllocatePaymentRequest;
use App\Modules\Purchasing\Http\Requests\SaveSupplierPaymentRequest;
use App\Modules\Purchasing\Http\Resources\StatusHistoryResource;
use App\Modules\Purchasing\Http\Resources\SupplierPaymentResource;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Models\SupplierPaymentAllocation;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierPaymentController extends Controller
{
    use ResolvesPurchasingRecords;

    private const DETAIL = ['supplier', 'allocations.invoice', 'ledgerEntry', 'creator:id,ulid,name', 'approver:id,ulid,name'];

    /**
     * List supplier payments.
     *
     * Search: number, transaction reference. Filters: status, method, cheque_status, supplier_id,
     * date_from, date_to, unallocated (1 = has an unallocated amount, i.e. an advance).
     * Sort: created_at, payment_date, number, amount.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SupplierPayment::class);
        $user = $this->actor($request);

        $payments = ListQuery::for(
            SupplierPayment::query()->where('organization_id', $user->organizationId())->with(['supplier', 'creator:id,ulid,name']),
            $request,
        )
            ->searchable(['number', 'transaction_reference'])
            ->filters(self::filters($this))
            ->sorts(['created_at' => 'created_at', 'payment_date' => 'payment_date', 'number' => 'number', 'amount' => 'amount'], ['-created_at'])
            ->paginate();

        return SupplierPaymentResource::collection($payments);
    }

    /**
     * The filter set shared with the purchasing reports.
     *
     * @return array<string, \Closure>
     */
    public static function filters(self $c): array
    {
        return [
            'status' => function (Builder $query, string $value) use ($c): void {
                $c->assertEnum(SupplierPaymentStatus::class, $value, 'filter');
                $query->where('status', $value);
            },
            'method' => function (Builder $query, string $value) use ($c): void {
                $c->assertEnum(PaymentMethod::class, $value, 'filter');
                $query->where('method', $value);
            },
            'cheque_status' => function (Builder $query, string $value) use ($c): void {
                $c->assertEnum(ChequeStatus::class, $value, 'filter');
                $query->where('cheque_status', $value);
            },
            'supplier_id' => $c->supplierFilter(),
            'date_from' => fn (Builder $query, string $value) => $query->where('payment_date', '>=', $c->date($value)),
            'date_to' => fn (Builder $query, string $value) => $query->where('payment_date', '<=', $c->date($value)),
            'unallocated' => fn (Builder $query, string $value) => $value === '1'
                ? $query->whereColumn('allocated_amount', '<', 'amount')->whereIn('status', ['draft', 'approved', 'posted'])
                : null,
        ];
    }

    /**
     * Record a payment (draft), optionally with allocations to invoices.
     */
    public function store(SaveSupplierPaymentRequest $request, ManageSupplierPayments $action): SupplierPaymentResource
    {
        return $this->detail($action->create($this->actor($request), $request->validated()))->withMessage('Supplier payment recorded.');
    }

    public function show(SupplierPayment $supplierPayment): SupplierPaymentResource
    {
        Gate::authorize('view', $supplierPayment);

        return $this->detail($supplierPayment);
    }

    /**
     * Change a draft payment.
     */
    public function update(SaveSupplierPaymentRequest $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        return $this->detail($action->update($this->actor($request), $supplierPayment, $request->validated()))->withMessage('Supplier payment updated.');
    }

    /**
     * Allocate (more of) the payment to invoices; a posted payment settles them at once.
     */
    public function allocate(AllocatePaymentRequest $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('allocate', $supplierPayment);

        return $this->detail($action->allocate($this->actor($request), $supplierPayment, $request->validated('allocations')))->withMessage('Payment allocated.');
    }

    /**
     * Release a planned (not yet applied) allocation.
     */
    public function releaseAllocation(ReasonRequest $request, SupplierPayment $supplierPayment, SupplierPaymentAllocation $allocation, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('allocate', $supplierPayment);

        return $this->detail($action->releaseAllocation($this->actor($request), $supplierPayment, $allocation, $request->reason()))->withMessage('Allocation released.');
    }

    public function approve(Request $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('approve', $supplierPayment);

        return $this->detail($action->approve($this->actor($request), $supplierPayment))->withMessage('Supplier payment approved.');
    }

    public function cancel(OptionalReasonRequest $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('update', $supplierPayment);

        return $this->detail($action->cancel($this->actor($request), $supplierPayment, $request->reason()))->withMessage('Supplier payment cancelled.');
    }

    /**
     * Post to the supplier account (not for cheques: record clearance instead).
     */
    public function post(Request $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('post', $supplierPayment);

        return $this->detail($action->post($this->actor($request), $supplierPayment))->withMessage('Supplier payment posted.');
    }

    public function reverse(ReasonRequest $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('reverse', $supplierPayment);

        return $this->detail($action->reverse($this->actor($request), $supplierPayment, $request->reason()))->withMessage('Supplier payment reversed.');
    }

    public function depositCheque(Request $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('post', $supplierPayment);

        return $this->detail($action->depositCheque($this->actor($request), $supplierPayment))->withMessage('Cheque marked as deposited.');
    }

    /**
     * Cheque cleared: posts the payment to the supplier account.
     */
    public function clearCheque(Request $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('post', $supplierPayment);

        return $this->detail($action->clearCheque($this->actor($request), $supplierPayment))->withMessage('Cheque cleared and payment posted.');
    }

    /**
     * Cheque bounced (reason required): reverses the payment if it had cleared.
     */
    public function bounceCheque(ReasonRequest $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('post', $supplierPayment);

        return $this->detail($action->bounceCheque($this->actor($request), $supplierPayment, $request->reason()))->withMessage('Cheque recorded as bounced.');
    }

    public function cancelCheque(ReasonRequest $request, SupplierPayment $supplierPayment, ManageSupplierPayments $action): SupplierPaymentResource
    {
        Gate::authorize('post', $supplierPayment);

        return $this->detail($action->cancelCheque($this->actor($request), $supplierPayment, $request->reason()))->withMessage('Cheque cancelled.');
    }

    public function approvals(SupplierPayment $supplierPayment, StatusHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplierPayment);

        return StatusHistoryResource::collection($history->for(DocumentKind::SupplierPayment, $supplierPayment));
    }

    public function history(Request $request, SupplierPayment $supplierPayment, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplierPayment);

        return RecordHistoryResource::collection($trail->for($supplierPayment, $request));
    }

    private function detail(SupplierPayment $payment): SupplierPaymentResource
    {
        return SupplierPaymentResource::make($payment->load(self::DETAIL));
    }
}
