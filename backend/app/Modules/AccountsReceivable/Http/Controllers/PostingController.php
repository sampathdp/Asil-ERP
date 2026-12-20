<?php

namespace App\Modules\AccountsReceivable\Http\Controllers;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions as P;
use App\Modules\AccountsReceivable\Actions\ManageCustomerAdjustments;
use App\Modules\AccountsReceivable\Actions\PostReceivables;
use App\Modules\AccountsReceivable\Enums\AdjustmentType;
use App\Modules\AccountsReceivable\Http\Presenter;
use App\Modules\AccountsReceivable\Models\CustomerAdjustment;
use App\Modules\AccountsReceivable\Models\CustomerCreditPosting;
use App\Modules\AccountsReceivable\Services\ArScope;
use App\Modules\CustomerReturns\Models\CustomerCreditNote;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Posting of sales invoices and customer credit notes into receivables, credit allocations and adjustments.
 */
class PostingController extends ArController
{
    /** Issued invoices not yet posted to receivables. */
    public function pendingInvoices(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::POST_INVOICES, P::VIEW_DETAILS);
        $rows = ArScope::documents($user, SalesInvoice::query(), true, 'customer_id', 'branch_id')
            ->where('status', 'issued')->where('financial_posting_status', PostReceivables::PENDING)->orderBy('id')->limit(500)->get();

        return $this->ok($rows->map(fn (SalesInvoice $i) => [
            'id' => $i->ulid, 'number' => $i->number, 'customer' => ['code' => $i->customer_code, 'name' => $i->customer_name],
            'invoice_date' => $i->invoice_date->toDateString(), 'due_date' => $i->due_date?->toDateString(), 'total' => $i->total, 'currency_code' => $i->currency_code,
        ])->all());
    }

    /** Post one issued invoice to the customer ledger (idempotent: a posted invoice is refused with 409). */
    public function postInvoice(Request $request, SalesInvoice $salesInvoice, PostReceivables $action): JsonResponse
    {
        $user = $this->allow($request, P::POST_INVOICES);
        ArScope::assertCovers($user, $salesInvoice, true);
        $row = $action->postInvoice($user, $salesInvoice);

        return $this->ok(['invoice_id' => $salesInvoice->ulid, 'receivable_id' => $row->ulid, 'total' => $row->total, 'due_date' => $row->due_date->toDateString()], 'Invoice posted to receivables.', 201);
    }

    /** Post every issued invoice that is still pending. */
    public function postPending(Request $request, PostReceivables $action): JsonResponse
    {
        $user = $this->allow($request, P::POST_INVOICES);

        return $this->ok(['posted' => $action->postAllPending($user)], 'Pending invoices posted.');
    }

    /** Reverse the posting of an invoice that has no allocations (reason required). */
    public function reverseInvoice(ReasonRequest $request, SalesInvoice $salesInvoice, PostReceivables $action): JsonResponse
    {
        $user = $this->allow($request, P::REVERSE_INVOICES);
        ArScope::assertCovers($user, $salesInvoice, true);
        $action->reverseInvoice($user, $salesInvoice, $request->reason());

        return $this->ok(null, 'Invoice posting reversed.');
    }

    /** Credit notes (issued) with their financial posting state. Filter: posting_status. */
    public function creditNotes(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::CREDITS_VIEW);
        $query = ArScope::documents($user, CustomerCreditNote::query(), true)->where('status', 'issued');
        $page = ListQuery::for($query, $request)
            ->searchUsing(fn (Builder $q, string $t) => $q->where(fn (Builder $w) => $w->where('number', 'like', '%'.addcslashes($t, '%_\\').'%')->orWhere('customer_name', 'like', '%'.addcslashes($t, '%_\\').'%')))
            ->filters(['posting_status' => fn (Builder $q, string $v) => $q->where('financial_posting_status', $v)])
            ->sorts(['created_at' => 'created_at', 'number' => 'number', 'total' => 'total'], ['-created_at'])
            ->paginate();

        return $this->page($page, fn (CustomerCreditNote $n) => [
            'id' => $n->ulid, 'number' => $n->number, 'customer' => ['code' => $n->customer_code, 'name' => $n->customer_name],
            'credit_date' => $n->credit_date->toDateString(), 'total' => $n->total, 'currency_code' => $n->currency_code, 'posting_status' => $n->financial_posting_status,
        ]);
    }

    /** Post an issued credit note: reduces the receivable and applies to the original invoice as far as it still owes. */
    public function postCreditNote(Request $request, CustomerCreditNote $creditNote, PostReceivables $action): JsonResponse
    {
        $user = $this->allow($request, P::CREDITS_POST);
        ArScope::assertCovers($user, $creditNote, true);

        return $this->ok(Presenter::posting($action->postCreditNote($user, $creditNote)), 'Credit note posted to receivables.', 201);
    }

    public function postings(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::CREDITS_VIEW);
        $page = ListQuery::for(ArScope::documents($user, CustomerCreditPosting::query()), $request)
            ->filters(['status' => fn (Builder $q, string $v) => $q->where('status', $v)])
            ->sorts(['created_at' => 'created_at'], ['-created_at'])->paginate();

        return $this->page($page, fn (CustomerCreditPosting $k) => Presenter::posting($k));
    }

    public function showPosting(Request $request, CustomerCreditPosting $posting): JsonResponse
    {
        $user = $this->allow($request, P::CREDITS_VIEW);
        ArScope::assertCovers($user, $posting);

        return $this->ok(Presenter::posting($posting));
    }

    public function reversePosting(ReasonRequest $request, CustomerCreditPosting $posting, PostReceivables $action): JsonResponse
    {
        $user = $this->allow($request, P::CREDITS_REVERSE);
        ArScope::assertCovers($user, $posting);

        return $this->ok(Presenter::posting($action->reverseCreditPosting($user, $posting, $request->reason())), 'Credit posting reversed.');
    }

    /** Apply part of a posted credit to invoices. */
    public function allocatePosting(Request $request, CustomerCreditPosting $posting, PostReceivables $action): JsonResponse
    {
        $user = $this->allow($request, P::CREDITS_ALLOCATE);
        ArScope::assertCovers($user, $posting);
        $data = $request->validate([
            'allocations' => ['required', 'array', 'min:1', 'max:100'],
            'allocations.*.invoice_id' => ['required', 'string', 'size:26'],
            'allocations.*.amount' => $this->amountRule(),
        ]);

        return $this->ok(Presenter::posting($action->allocateCredit($user, $posting, $data['allocations'])), 'Credit allocated.');
    }

    // ---- adjustments -----------------------------------------------------------------------------

    public function adjustments(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::ADJUSTMENTS_VIEW);
        $page = ListQuery::for(ArScope::documents($user, CustomerAdjustment::query(), true), $request)
            ->filters(['status' => fn (Builder $q, string $v) => $q->where('status', $v)])
            ->sorts(['created_at' => 'created_at', 'amount' => 'amount'], ['-created_at'])->paginate();

        return $this->page($page, fn (CustomerAdjustment $a) => Presenter::adjustment($a));
    }

    /** Request an adjustment; a different user approves it. Amounts are never typed as a new balance. */
    public function storeAdjustment(Request $request, ManageCustomerAdjustments $action): JsonResponse
    {
        $user = $this->allow($request, P::ADJUSTMENTS_CREATE);
        $data = $request->validate([
            'customer_id' => ['required', 'string', 'size:26'],
            'adjustment_type' => ['required', Rule::enum(AdjustmentType::class)],
            'amount' => ['required', 'string', 'regex:'.Amounts::REGEX],
            'adjustment_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'document_file_id' => ['nullable', 'string', 'size:26'],
        ]);

        return $this->ok(Presenter::adjustment($action->create($user, $data)), 'Adjustment requested.', 201);
    }

    public function approveAdjustment(Request $request, CustomerAdjustment $adjustment, ManageCustomerAdjustments $action): JsonResponse
    {
        $user = $this->allow($request, P::ADJUSTMENTS_APPROVE);
        ArScope::assertCovers($user, $adjustment, true);

        return $this->ok(Presenter::adjustment($action->approve($user, $adjustment)), 'Adjustment approved and posted.');
    }

    public function rejectAdjustment(ReasonRequest $request, CustomerAdjustment $adjustment, ManageCustomerAdjustments $action): JsonResponse
    {
        $user = $this->allow($request, P::ADJUSTMENTS_APPROVE);
        ArScope::assertCovers($user, $adjustment, true);

        return $this->ok(Presenter::adjustment($action->reject($user, $adjustment, $request->reason())), 'Adjustment rejected.');
    }
}
