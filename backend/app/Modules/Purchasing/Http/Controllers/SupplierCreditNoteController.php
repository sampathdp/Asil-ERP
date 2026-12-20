<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Http\Resources\RecordHistoryResource;
use App\Modules\Audit\Services\AuditTrail;
use App\Modules\Inventory\Http\Requests\OptionalReasonRequest;
use App\Modules\Purchasing\Actions\ManageSupplierCreditNotes;
use App\Modules\Purchasing\Enums\CreditNoteReason;
use App\Modules\Purchasing\Enums\CreditNoteStatus;
use App\Modules\Purchasing\Enums\DocumentKind;
use App\Modules\Purchasing\Http\Controllers\Concerns\ResolvesPurchasingRecords;
use App\Modules\Purchasing\Http\Requests\SaveSupplierCreditNoteRequest;
use App\Modules\Purchasing\Http\Resources\StatusHistoryResource;
use App\Modules\Purchasing\Http\Resources\SupplierCreditNoteResource;
use App\Modules\Purchasing\Models\SupplierCreditNote;
use App\Modules\Purchasing\Models\SupplierInvoice;
use App\Modules\Purchasing\Services\StatusHistory;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierCreditNoteController extends Controller
{
    use ResolvesPurchasingRecords;

    private const DETAIL = ['supplier', 'invoice', 'lines', 'creator:id,ulid,name', 'approver:id,ulid,name'];

    /**
     * List supplier credit notes.
     *
     * Search: number, supplier credit note number. Filters: status, reason_type, supplier_id,
     * supplier_invoice_id, date_from, date_to. Sort: created_at, credit_date, number.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SupplierCreditNote::class);
        $user = $this->actor($request);

        $notes = ListQuery::for(
            SupplierCreditNote::query()->where('organization_id', $user->organizationId())->with(['supplier', 'invoice']),
            $request,
        )
            ->searchable(['number', 'credit_note_number'])
            ->filters([
                'status' => function (Builder $query, string $value): void {
                    $this->assertEnum(CreditNoteStatus::class, $value, 'filter');
                    $query->where('status', $value);
                },
                'reason_type' => function (Builder $query, string $value): void {
                    $this->assertEnum(CreditNoteReason::class, $value, 'filter');
                    $query->where('reason_type', $value);
                },
                'supplier_id' => $this->supplierFilter(),
                'supplier_invoice_id' => fn (Builder $query, string $ulid) => $query->whereIn('supplier_invoice_id', SupplierInvoice::query()->select('id')->where('ulid', $ulid)),
                'date_from' => fn (Builder $query, string $value) => $query->where('credit_date', '>=', $this->date($value)),
                'date_to' => fn (Builder $query, string $value) => $query->where('credit_date', '<=', $this->date($value)),
            ])
            ->sorts(['created_at' => 'created_at', 'credit_date' => 'credit_date', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return SupplierCreditNoteResource::collection($notes);
    }

    public function store(SaveSupplierCreditNoteRequest $request, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        return $this->detail($action->create($this->actor($request), $request->validated()))->withMessage('Supplier credit note recorded.');
    }

    public function show(SupplierCreditNote $supplierCreditNote): SupplierCreditNoteResource
    {
        Gate::authorize('view', $supplierCreditNote);

        return $this->detail($supplierCreditNote);
    }

    public function update(SaveSupplierCreditNoteRequest $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        return $this->detail($action->update($this->actor($request), $supplierCreditNote, $request->validated()))->withMessage('Supplier credit note updated.');
    }

    public function submit(Request $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        Gate::authorize('update', $supplierCreditNote);

        return $this->detail($action->submit($this->actor($request), $supplierCreditNote))->withMessage('Credit note submitted for approval.');
    }

    public function approve(Request $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        Gate::authorize('approve', $supplierCreditNote);

        return $this->detail($action->approve($this->actor($request), $supplierCreditNote))->withMessage('Credit note approved.');
    }

    public function reject(ReasonRequest $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        Gate::authorize('approve', $supplierCreditNote);

        return $this->detail($action->reject($this->actor($request), $supplierCreditNote, $request->reason()))->withMessage('Credit note rejected.');
    }

    public function cancel(OptionalReasonRequest $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        Gate::authorize('update', $supplierCreditNote);

        return $this->detail($action->cancel($this->actor($request), $supplierCreditNote, $request->reason()))->withMessage('Credit note cancelled.');
    }

    /**
     * Post the credit to the supplier account (once); applies it to the linked invoice.
     */
    public function post(Request $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        Gate::authorize('post', $supplierCreditNote);

        return $this->detail($action->post($this->actor($request), $supplierCreditNote))->withMessage('Credit note posted.');
    }

    public function reverse(ReasonRequest $request, SupplierCreditNote $supplierCreditNote, ManageSupplierCreditNotes $action): SupplierCreditNoteResource
    {
        Gate::authorize('reverse', $supplierCreditNote);

        return $this->detail($action->reverse($this->actor($request), $supplierCreditNote, $request->reason()))->withMessage('Credit note reversed.');
    }

    public function approvals(SupplierCreditNote $supplierCreditNote, StatusHistory $history): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplierCreditNote);

        return StatusHistoryResource::collection($history->for(DocumentKind::SupplierCreditNote, $supplierCreditNote));
    }

    public function history(Request $request, SupplierCreditNote $supplierCreditNote, AuditTrail $trail): AnonymousResourceCollection
    {
        Gate::authorize('view', $supplierCreditNote);

        return RecordHistoryResource::collection($trail->for($supplierCreditNote, $request));
    }

    private function detail(SupplierCreditNote $note): SupplierCreditNoteResource
    {
        return SupplierCreditNoteResource::make($note->load(self::DETAIL));
    }
}
