<?php

namespace App\Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Actions\ManageSalesInvoices;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Enums\SalesInvoiceStatus;
use App\Modules\Sales\Http\Controllers\Concerns\ResolvesSalesOrders;
use App\Modules\Sales\Http\Requests\CreateSalesInvoiceRequest;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Http\Resources\SalesInvoiceResource;
use App\Modules\Sales\Http\Resources\SalesOrderResource;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SalesInvoiceController extends Controller
{
    use ResolvesSalesOrders;

    private const DETAIL = ['order', 'creator:id,ulid,name', 'issuer:id,ulid,name', 'items.product:id,ulid', 'items.dispatchItem.dispatch'];

    /**
     * List sales invoices. Search: number, customer name or code, order number.
     * Filters: status, customer_id, sales_order_id, date_from, date_to, payment_terms. Sort: created_at, invoice_date, number, total.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SalesInvoice::class);
        $user = $this->actor($request);

        $rows = ListQuery::for(
            SalesScope::documents($user, SalesInvoice::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
                ->with(['order'])->withCount('items'),
            $request,
        )
            ->searchUsing(function (Builder $q, string $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('customer_name', 'like', $like)->orWhere('customer_code', 'like', $like)
                    ->orWhereIn('sales_order_id', SalesOrder::query()->select('id')->where('number', 'like', $like)));
            })
            ->filters([
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(SalesInvoiceStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'customer_id' => fn (Builder $q, string $ulid) => $q->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $ulid)),
                'sales_order_id' => fn (Builder $q, string $ulid) => $q->whereIn('sales_order_id', SalesOrder::query()->select('id')->where('ulid', $ulid)),
                'payment_terms' => fn (Builder $q, string $v) => $q->where('payment_terms', $v),
                'date_from' => fn (Builder $q, string $v) => $q->where('invoice_date', '>=', $this->date($v)),
                'date_to' => fn (Builder $q, string $v) => $q->where('invoice_date', '<=', $this->date($v)),
            ])
            ->sorts(['created_at' => 'created_at', 'invoice_date' => 'invoice_date', 'number' => 'number', 'total' => 'total'], ['-created_at'])
            ->paginate();

        return SalesInvoiceResource::collection($rows);
    }

    /**
     * Invoice dispatched quantities. Never more than dispatched and not yet invoiced. Needs sales_invoices.create.
     */
    public function store(CreateSalesInvoiceRequest $request, ManageSalesInvoices $action): SalesInvoiceResource
    {
        $user = $this->actor($request);
        $order = $this->orderInScope($user, (string) $request->validated('sales_order_id'));

        return $this->detail($action->create($user, $order, $request->validated()))->withMessage('Invoice created.');
    }

    public function show(SalesInvoice $salesInvoice): SalesInvoiceResource
    {
        Gate::authorize('view', $salesInvoice);

        return $this->detail($salesInvoice);
    }

    public function issue(Request $request, SalesInvoice $salesInvoice, ManageSalesInvoices $action): SalesInvoiceResource
    {
        Gate::authorize('issue', $salesInvoice);

        return $this->detail($action->issue($this->actor($request), $salesInvoice))->withMessage('Invoice issued.');
    }

    /**
     * Cancel an invoice and release its quantities for re-invoicing (reason required).
     */
    public function cancel(ReasonRequest $request, SalesInvoice $salesInvoice, ManageSalesInvoices $action): SalesInvoiceResource
    {
        Gate::authorize('cancel', $salesInvoice);

        return $this->detail($action->cancel($this->actor($request), $salesInvoice, $request->reason()))->withMessage('Invoice cancelled.');
    }

    /**
     * Mark a fully invoiced order as completed.
     */
    public function completeOrder(Request $request, SalesOrder $salesOrder, ManageSalesInvoices $action): SalesOrderResource
    {
        Gate::authorize('update', $salesOrder);
        $order = $action->completeOrder($this->actor($request), $salesOrder);

        return SalesOrderResource::make($order->load(['customer:id,ulid', 'representative', 'warehouse', 'creator:id,ulid,name', 'approver:id,ulid,name', 'items.product:id,ulid'])->loadCount('items'))->withMessage('Sales order completed.');
    }

    public function approvals(SalesInvoice $salesInvoice, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesInvoice);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::Invoice, $salesInvoice));
    }

    public function history(Request $request, SalesInvoice $salesInvoice, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $salesInvoice);

        return RecordHistoryResource::collection($trail->for($salesInvoice, $request));
    }

    private function detail(SalesInvoice $invoice): SalesInvoiceResource
    {
        return SalesInvoiceResource::make($invoice->load(self::DETAIL)->loadCount('items'));
    }
}
