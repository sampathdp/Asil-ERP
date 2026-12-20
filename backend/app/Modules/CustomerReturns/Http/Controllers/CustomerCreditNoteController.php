<?php

namespace App\Modules\CustomerReturns\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\CustomerReturns\Actions\ManageCustomerCreditNotes;
use App\Modules\CustomerReturns\Enums\CreditNoteStatus;
use App\Modules\CustomerReturns\Http\Requests\CreateCreditNoteRequest;
use App\Modules\CustomerReturns\Http\Resources\CustomerCreditNoteResource;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\CustomerReturns\Models\CustomerReturn;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\InventoryScope;
use App\Modules\Sales\Enums\SalesDocumentKind;
use App\Modules\Sales\Http\Controllers\Concerns\ResolvesSalesOrders;
use App\Modules\Sales\Http\Resources\SalesHistoryResource;
use App\Modules\Sales\Services\SalesHistory;
use App\Modules\Sales\Services\SalesScope;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CustomerCreditNoteController extends Controller
{
    use ResolvesSalesOrders;

    private const DETAIL = ['customerReturn', 'invoice', 'creator:id,ulid,name', 'issuer:id,ulid,name', 'items.product:id,ulid', 'items.returnItem:id,ulid'];

    /**
     * List customer credit notes. Search: number, customer, return number. Filters: status, customer_id, customer_return_id, date_from, date_to.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', CustomerCreditNote::class);
        $user = $this->actor($request);

        $rows = ListQuery::for(
            SalesScope::documents($user, CustomerCreditNote::query())
                ->whereIn('customer_return_id', CustomerReturn::query()->select('id')->whereIn('warehouse_id', InventoryScope::warehouseIds($user)))
                ->with(['customerReturn', 'invoice'])->withCount('items'),
            $request,
        )
            ->searchUsing(function (Builder $q, string $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('customer_name', 'like', $like)->orWhere('customer_code', 'like', $like)
                    ->orWhereIn('customer_return_id', CustomerReturn::query()->select('id')->where('number', 'like', $like)));
            })
            ->filters([
                'status' => function (Builder $q, string $v): void {
                    $this->assertEnum(CreditNoteStatus::class, $v, 'filter');
                    $q->where('status', $v);
                },
                'customer_id' => fn (Builder $q, string $ulid) => $q->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $ulid)),
                'customer_return_id' => fn (Builder $q, string $ulid) => $q->whereIn('customer_return_id', CustomerReturn::query()->select('id')->where('ulid', $ulid)),
                'date_from' => fn (Builder $q, string $v) => $q->where('credit_date', '>=', $this->date($v)),
                'date_to' => fn (Builder $q, string $v) => $q->where('credit_date', '<=', $this->date($v)),
            ])
            ->sorts(['created_at' => 'created_at', 'credit_date' => 'credit_date', 'number' => 'number', 'total' => 'total'], ['-created_at'])
            ->paginate();

        return CustomerCreditNoteResource::collection($rows);
    }

    /**
     * Credit accepted goods of a completed return. Never more than accepted and not yet credited. No refund or settlement is made.
     */
    public function store(CreateCreditNoteRequest $request, ManageCustomerCreditNotes $action): CustomerCreditNoteResource
    {
        $user = $this->actor($request);
        $return = SalesScope::documents($user, CustomerReturn::query())->whereIn('warehouse_id', InventoryScope::warehouseIds($user))
            ->where('ulid', (string) $request->validated('customer_return_id'))->first();
        if ($return === null) {
            throw ValidationException::withMessages(['customer_return_id' => 'The selected return does not exist.']);
        }

        return $this->detail($action->create($user, $return, $request->validated()))->withMessage('Credit note created.');
    }

    public function show(CustomerCreditNote $customerCreditNote): CustomerCreditNoteResource
    {
        Gate::authorize('view', $customerCreditNote);

        return $this->detail($customerCreditNote);
    }

    public function issue(Request $request, CustomerCreditNote $customerCreditNote, ManageCustomerCreditNotes $action): CustomerCreditNoteResource
    {
        Gate::authorize('issue', $customerCreditNote);

        return $this->detail($action->issue($this->actor($request), $customerCreditNote))->withMessage('Credit note issued.');
    }

    public function cancel(ReasonRequest $request, CustomerCreditNote $customerCreditNote, ManageCustomerCreditNotes $action): CustomerCreditNoteResource
    {
        Gate::authorize('cancel', $customerCreditNote);

        return $this->detail($action->cancel($this->actor($request), $customerCreditNote, $request->reason()))->withMessage('Credit note cancelled.');
    }

    public function approvals(CustomerCreditNote $customerCreditNote, SalesHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $customerCreditNote);

        return SalesHistoryResource::collection($history->for(SalesDocumentKind::CreditNote, $customerCreditNote));
    }

    public function history(Request $request, CustomerCreditNote $customerCreditNote, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $customerCreditNote);

        return RecordHistoryResource::collection($trail->for($customerCreditNote, $request));
    }

    private function detail(CustomerCreditNote $note): CustomerCreditNoteResource
    {
        return CustomerCreditNoteResource::make($note->load(self::DETAIL)->loadCount('items'));
    }
}
