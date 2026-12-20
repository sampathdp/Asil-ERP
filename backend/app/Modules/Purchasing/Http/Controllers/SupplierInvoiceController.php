<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Purchasing\Actions\ManageSupplierInvoices;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Enums\MatchStatus;
use App\Modules\Purchasing\Enums\SupplierInvoiceStatus;
use App\Modules\Purchasing\Http\Controllers\Concerns\ResolvesPurchasingRecords;
use App\Modules\Purchasing\Http\Requests\SaveSupplierInvoiceRequest;
use App\Modules\Purchasing\Http\Resources\StatusHistoryResource;
use App\Modules\Purchasing\Http\Resources\SupplierInvoiceResource;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierInvoiceController extends Controller
{
    use ResolvesPurchasingRecords;

    private const DETAIL = [
        'supplier', 'supplierTerms', 'order', 'receipts', 'matches', 'ledgerEntry', 'creator:id,ulid,name',
        'approver:id,ulid,name', 'poster:id,ulid,name', 'lines.orderLine', 'lines.receiptLine', 'lines.product',
    ];

    /**
     * List supplier invoices.
     *
     * Search: invoice number, internal reference. Filters: status, match_status, supplier_id, purchase_order_id,
     * date_from, date_to (invoice date), due_from, due_to, unpaid (1 = posted with a balance), overdue (1).
     * Sort: created_at, invoice_date, due_date, internal_reference.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SupplierInvoice::class);
        $user = $this->actor($request);

        $invoices = ListQuery::for(
            SupplierInvoice::query()->where('organization_id', $user->organizationId())->with(['supplier', 'order'])->withCount('lines'),
            $request,
        )
            ->searchable(['invoice_number', 'internal_reference'])
            ->filters(self::filters($this))
            ->sorts(['created_at' => 'created_at', 'invoice_date' => 'invoice_date', 'due_date' => 'due_date', 'internal_reference' => 'internal_reference'], ['-created_at'])
            ->paginate();

        return SupplierInvoiceResource::collection($invoices);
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
                $c->assertEnum(SupplierInvoiceStatus::class, $value, 'filter');
                $query->where('status', $value);
            },
            'match_status' => function (Builder $query, string $value) use ($c): void {
                $c->assertEnum(MatchStatus::class, $value, 'filter');
                $query->where('match_status', $value);
            },
            'supplier_id' => $c->supplierFilter(),
            'purchase_order_id' => fn (Builder $query, string $ulid) => $query->whereIn('purchase_order_id', PurchaseOrder::query()->select('id')->where('ulid', $ulid)),
            'date_from' => fn (Builder $query, string $value) => $query->where('invoice_date', '>=', $c->date($value)),
            'date_to' => fn (Builder $query, string $value) => $query->where('invoice_date', '<=', $c->date($value)),
            'due_from' => fn (Builder $query, string $value) => $query->where('due_date', '>=', $c->date($value)),
            'due_to' => fn (Builder $query, string $value) => $query->where('due_date', '<=', $c->date($value)),
            'unpaid' => fn (Builder $query, string $value) => $value === '1'
                ? $query->whereIn('status', ['posted', 'partially_paid'])
                : null,
            'overdue' => fn (Builder $query, string $value) => $value === '1'
                ? $query->whereIn('status', ['posted', 'partially_paid'])->where('due_date', '<', now()->toDateString())
                : null,
        ];
    }

    /**
     * Record a supplier invoice (draft). Rejects a supplier invoice number already recorded for the supplier.
     */
    public function store(SaveSupplierInvoiceRequest $request, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        return $this->detail($action->create($this->actor($request), $request->validated()))->withMessage('Supplier invoice recorded.');
    }

    /**
     * Show an invoice with its lines, receipts and matching findings.
     */
    public function show(SupplierInvoice $supplierInvoice): SupplierInvoiceResource
    {
        Gate::authorize('view', $supplierInvoice);

        return $this->detail($supplierInvoice);
    }

    /**
     * Change a draft or rejected invoice.
     */
    public function update(SaveSupplierInvoiceRequest $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        return $this->detail($action->update($this->actor($request), $supplierInvoice, $request->validated()))->withMessage('Supplier invoice updated.');
    }

    /**
     * Submit for approval; runs the three-way match.
     */
    public function submit(Request $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('submit', $supplierInvoice);

        return $this->detail($action->submit($this->actor($request), $supplierInvoice))->withMessage('Supplier invoice submitted for approval.');
    }

    /**
     * Run the three-way match again.
     */
    public function rematch(Request $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('view', $supplierInvoice);
        Gate::authorize('update', $supplierInvoice);

        return $this->detail($action->rematch($this->actor($request), $supplierInvoice))->withMessage('Matching refreshed.');
    }

    /**
     * Approve. With matching variances an exception reason is required.
     */
    public function approve(Request $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('approve', $supplierInvoice);
        $data = $request->validate(['exception_reason' => ['nullable', 'string', 'max:500']]);

        return $this->detail($action->approve($this->actor($request), $supplierInvoice, $data['exception_reason'] ?? null))->withMessage('Supplier invoice approved.');
    }

    public function reject(ReasonRequest $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('approve', $supplierInvoice);

        return $this->detail($action->reject($this->actor($request), $supplierInvoice, $request->reason()))->withMessage('Supplier invoice rejected.');
    }

    public function dispute(ReasonRequest $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('approve', $supplierInvoice);

        return $this->detail($action->dispute($this->actor($request), $supplierInvoice, $request->reason()))->withMessage('Supplier invoice marked as disputed.');
    }

    public function cancel(OptionalReasonRequest $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('update', $supplierInvoice);

        return $this->detail($action->cancel($this->actor($request), $supplierInvoice, $request->reason()))->withMessage('Supplier invoice cancelled.');
    }

    /**
     * Post to the supplier account (a payable); once only.
     */
    public function post(Request $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('post', $supplierInvoice);

        return $this->detail($action->post($this->actor($request), $supplierInvoice))->withMessage('Supplier invoice posted.');
    }

    /**
     * Reverse a posted invoice that has no payments or credits applied.
     */
    public function reverse(ReasonRequest $request, SupplierInvoice $supplierInvoice, ManageSupplierInvoices $action): SupplierInvoiceResource
    {
        Gate::authorize('reverse', $supplierInvoice);

        return $this->detail($action->reverse($this->actor($request), $supplierInvoice, $request->reason()))->withMessage('Supplier invoice reversed.');
    }

    public function approvals(SupplierInvoice $supplierInvoice, StatusHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplierInvoice);

        return StatusHistoryResource::collection($history->for(DocumentKind::SupplierInvoice, $supplierInvoice));
    }

    public function history(Request $request, SupplierInvoice $supplierInvoice, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplierInvoice);

        return RecordHistoryResource::collection($trail->for($supplierInvoice, $request));
    }

    private function detail(SupplierInvoice $invoice): SupplierInvoiceResource
    {
        return SupplierInvoiceResource::make($invoice->load(self::DETAIL)->loadCount('lines'));
    }
}
