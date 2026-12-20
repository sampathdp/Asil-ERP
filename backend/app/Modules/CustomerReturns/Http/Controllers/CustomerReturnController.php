<?php

namespace App\Modules\CustomerReturns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\CustomerReturns\Actions\ManageCustomerReturns;
use App\Modules\CustomerReturns\Enums\CustomerReturnStatus;
use App\Modules\CustomerReturns\Http\Requests\InspectReturnRequest;
use App\Modules\CustomerReturns\Http\Requests\ReceiveReturnRequest;
use App\Modules\CustomerReturns\Http\Requests\SaveCustomerReturnRequest;
use App\Modules\CustomerReturns\Http\Resources\CustomerReturnResource;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesInvoiceStatus;
use App\Modules\Sales\Http\Controllers\Concerns\ResolvesSalesOrders;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesInvoiceItem;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Http\ApiResponse;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CustomerReturnController extends Controller
{
    use ResolvesSalesOrders;

    private const DETAIL = ['invoice', 'order', 'warehouse', 'adjustment', 'creator:id,ulid,name', 'approver:id,ulid,name', 'inspector:id,ulid,name', 'items.product:id,ulid', 'items.reason', 'items.invoiceItem:id,ulid', 'items.dispositions.location'];

    /**
     * List customer returns. Search: number, customer name or code, invoice number.
     * Filters: status, customer_id, sales_invoice_id, date_from, date_to. Sort: created_at, return_date, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', CustomerReturn::class);
        $user = $this->actor($request);

        $rows = ListQuery::for(
            SalesScope::documents($user, CustomerReturn::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['invoice', 'order', 'warehouse'])->withCount('items'),
            $request,
        )
            ->searchUsing(function (Builder $q, string $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('customer_name', 'like', $like)->orWhere('customer_code', 'like', $like)
                    ->orWhereIn('sales_invoice_id', SalesInvoice::query()->select('id')->where('number', 'like', $like)));
            })
            ->filters([
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(CustomerReturnStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'customer_id' => fn (Builder $q, string $ulid) => $q->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $ulid)),
                'sales_invoice_id' => fn (Builder $q, string $ulid) => $q->whereIn('sales_invoice_id', SalesInvoice::query()->select('id')->where('ulid', $ulid)),
                'date_from' => fn (Builder $q, string $v) => $q->where('return_date', '>=', $this->date($v)),
                'date_to' => fn (Builder $q, string $v) => $q->where('return_date', '<=', $this->date($v)),
            ])
            ->sorts(['created_at' => 'created_at', 'return_date' => 'return_date', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return CustomerReturnResource::collection($rows);
    }

    /**
     * Issued invoices the user may raise a return against. Search: invoice number, customer. Needs customer_returns.create.
     */
    public function invoices(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', CustomerReturn::class);
        $user = $this->actor($request);
        $term = trim((string) $request->query('search', ''));
        $query = SalesScope::documents($user, SalesInvoice::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->where('status', SalesInvoiceStatus::Issued->value);
        if ($term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';
            $query->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('customer_name', 'like', $like)->orWhere('customer_code', 'like', $like));
        }
        $rows = $query->orderByDesc('id')->limit(25)->get()->map(fn (SalesInvoice $i) => [
            'id' => $i->ulid, 'number' => $i->number, 'customer' => $i->customer_name, 'invoice_date' => $i->invoice_date->toDateString(),
        ]);

        return ApiResponse::message('Invoices.', ['invoices' => $rows->all()]);
    }

    /**
     * The lines of an issued invoice with how much of each can still be returned.
     */
    public function eligibleLines(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', CustomerReturn::class);
        $user = $this->actor($request);
        $data = $request->validate(['sales_invoice_id' => ['required', 'string', 'size:26']]);
        $invoice = $this->invoiceInScope($user, $data['sales_invoice_id']);
        $lines = SalesInvoiceItem::query()->where('sales_invoice_id', $invoice->id)->orderBy('line_no')->get()->map(fn (SalesInvoiceItem $l) => [
            'id' => $l->ulid,
            'line_no' => $l->line_no,
            'part_number' => $l->part_number,
            'description' => $l->description,
            'unit_code' => $l->unit_code,
            'quantity_invoiced' => $l->quantity,
            'quantity_returned' => $l->quantity_returned,
            'quantity_returnable' => (string) BigDecimal::of($l->quantity)->minus($l->quantity_returned)->toScale(4),
        ]);

        return ApiResponse::message('Eligible lines.', ['invoice' => ['id' => $invoice->ulid, 'number' => $invoice->number, 'status' => $invoice->status->value, 'customer' => $invoice->customer_name], 'lines' => $lines->all()]);
    }

    public function store(SaveCustomerReturnRequest $request, ManageCustomerReturns $action): CustomerReturnResource
    {
        $user = $this->actor($request);
        $invoice = $this->invoiceInScope($user, (string) $request->validated('sales_invoice_id'));

        return $this->detail($action->create($user, $invoice, $request->validated()))->withMessage('Return created.');
    }

    public function show(CustomerReturn $customerReturn): CustomerReturnResource
    {
        Gate::authorize('view', $customerReturn);

        return $this->detail($customerReturn);
    }

    public function update(SaveCustomerReturnRequest $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('update', $customerReturn);

        return $this->detail($action->update($this->actor($request), $customerReturn, $request->validated()))->withMessage('Return updated.');
    }

    public function submit(Request $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('submit', $customerReturn);

        return $this->detail($action->submit($this->actor($request), $customerReturn))->withMessage('Return submitted for approval.');
    }

    public function approve(Request $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('approve', $customerReturn);

        return $this->detail($action->approve($this->actor($request), $customerReturn))->withMessage('Return approved.');
    }

    public function reject(ReasonRequest $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('reject', $customerReturn);

        return $this->detail($action->reject($this->actor($request), $customerReturn, $request->reason()))->withMessage('Return rejected.');
    }

    public function returnToDraft(Request $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('update', $customerReturn);

        return $this->detail($action->returnToDraft($this->actor($request), $customerReturn))->withMessage('Return reopened as a draft.');
    }

    public function cancel(ReasonRequest $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('cancel', $customerReturn);

        return $this->detail($action->cancel($this->actor($request), $customerReturn, $request->reason()))->withMessage('Return cancelled.');
    }

    /**
     * Record the quantities that physically arrived. Moves no stock.
     */
    public function receive(ReceiveReturnRequest $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('receive', $customerReturn);

        return $this->detail($action->receive($this->actor($request), $customerReturn, $request->validated('lines')))->withMessage('Goods received.');
    }

    /**
     * Inspect the goods: rejected quantity and the disposition of the rest. Moves no stock.
     */
    public function inspect(InspectReturnRequest $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('inspect', $customerReturn);

        return $this->detail($action->inspect($this->actor($request), $customerReturn, $request->validated('lines')))->withMessage('Inspection recorded.');
    }

    /**
     * Post the inspected goods to stock (through the stock ledger) and complete the return. Never by the inspector.
     */
    public function dispose(Request $request, CustomerReturn $customerReturn, ManageCustomerReturns $action): CustomerReturnResource
    {
        Gate::authorize('dispose', $customerReturn);

        return $this->detail($action->dispose($this->actor($request), $customerReturn))->withMessage('Return posted to stock.');
    }

    public function approvals(CustomerReturn $customerReturn, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $customerReturn);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::CustomerReturn, $customerReturn));
    }

    public function history(Request $request, CustomerReturn $customerReturn, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $customerReturn);

        return RecordHistoryResource::collection($trail->for($customerReturn, $request));
    }

    private function invoiceInScope(OrganizationMember $user, string $ulid): SalesInvoice
    {
        $invoice = SalesScope::documents($user, SalesInvoice::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))->where('ulid', $ulid)->first();
        if ($invoice === null) {
            throw ValidationException::withMessages(['sales_invoice_id' => 'The selected invoice does not exist.']);
        }

        return $invoice;
    }

    private function detail(CustomerReturn $return): CustomerReturnResource
    {
        return CustomerReturnResource::make($return->load(self::DETAIL)->loadCount('items'));
    }
}
