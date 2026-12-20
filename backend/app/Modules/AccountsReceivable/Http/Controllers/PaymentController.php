<?php

namespace App\Modules\AccountsReceivable\Http\Controllers;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions as P;
use App\Modules\AccountsReceivable\Actions\ManageCustomerAdjustments;
use App\Modules\AccountsReceivable\Actions\ManageCustomerPayments;
use App\Modules\AccountsReceivable\Enums\PaymentMethod;
use App\Modules\AccountsReceivable\Enums\PaymentStatus;
use App\Modules\AccountsReceivable\Http\Presenter;
use App\Modules\AccountsReceivable\Models\CollectionDiscrepancy;
use App\Modules\AccountsReceivable\Models\CustomerAllocation;
use App\Modules\AccountsReceivable\Models\CustomerCheque;
use App\Modules\AccountsReceivable\Models\CustomerPayment;
use App\Modules\AccountsReceivable\Services\ArScope;
use App\Modules\Customers\Models\Customer;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Http\ListQuery;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Customer payments (cash, bank transfer, cheque), allocations, receipts, cheques and collections.
 */
class PaymentController extends ArController
{
    private const VIEW = [P::PAYMENTS_VIEW, P::COLLECTIONS_VIEW, P::TRANSFERS_VIEW, P::CHEQUES_VIEW];

    /**
     * List payments. Search: number, reference, customer. Filters: status, method, customer_id, representative_id, date_from, date_to.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->allow($request, ...self::VIEW);

        return $this->listing($request, $user, ArScope::documents($user, CustomerPayment::query(), true));
    }

    /** Bank transfers only (same records as payments, method = bank_transfer). */
    public function bankTransfers(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::TRANSFERS_VIEW, P::PAYMENTS_VIEW);

        return $this->listing($request, $user, ArScope::documents($user, CustomerPayment::query(), true)->where('method', 'bank_transfer'));
    }

    /** Collections made by sales representatives. */
    public function collections(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::COLLECTIONS_VIEW, P::PAYMENTS_VIEW);

        return $this->listing($request, $user, ArScope::documents($user, CustomerPayment::query(), true)->whereNotNull('collected_by_representative_id'));
    }

    /** @param Builder<CustomerPayment> $query */
    private function listing(Request $request, mixed $user, Builder $query): JsonResponse
    {
        $page = ListQuery::for($query, $request)
            ->searchUsing(function (Builder $q, string $term): void {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('number', 'like', $like)->orWhere('reference', 'like', $like)
                    ->orWhereIn('customer_id', Customer::query()->select('id')->where('shop_name', 'like', $like)->orWhere('code', 'like', $like)));
            })
            ->filters([
                'status' => fn (Builder $q, string $v) => $q->where('status', $v),
                'method' => fn (Builder $q, string $v) => $q->where('method', $v),
                'customer_id' => fn (Builder $q, string $v) => $q->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $v)),
                'representative_id' => fn (Builder $q, string $v) => $q->whereIn('collected_by_representative_id', DB::table('sales_representatives')->select('id')->where('ulid', $v)),
                'date_from' => fn (Builder $q, string $v) => $q->where('collection_date', '>=', $v),
                'date_to' => fn (Builder $q, string $v) => $q->where('collection_date', '<=', $v),
            ])
            ->sorts(['created_at' => 'created_at', 'collection_date' => 'collection_date', 'amount' => 'amount', 'number' => 'number'], ['-created_at'])
            ->paginate();

        return $this->page($page, fn (CustomerPayment $p) => Presenter::payment($p));
    }

    /**
     * Record a payment (draft). Cheques need the `cheque` block and customer_cheques.record.
     * Optional `allocations` reserve invoices; the amount may exceed them (the rest is an advance).
     */
    public function store(Request $request, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::PAYMENTS_CREATE);
        $data = $request->validate([
            'customer_id' => ['required', 'string', 'size:26'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'amount' => $this->amountRule(),
            'collection_date' => ['required', 'date_format:Y-m-d'],
            'representative_id' => ['nullable', 'string', 'size:26'],
            'reference' => ['nullable', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'account_last4' => ['nullable', 'string', 'max:20'],
            'transfer_date' => ['nullable', 'date_format:Y-m-d'],
            'slip_file_id' => ['nullable', 'string', 'size:26'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'cheque' => ['required_if:method,cheque', 'nullable', 'array'],
            'cheque.cheque_number' => ['required_with:cheque', 'string', 'max:30'],
            'cheque.bank_name' => ['required_with:cheque', 'string', 'max:100'],
            'cheque.bank_branch' => ['nullable', 'string', 'max:100'],
            'cheque.cheque_date' => ['required_with:cheque', 'date_format:Y-m-d'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'string', 'size:26'],
            'allocations.*.amount' => ['required_with:allocations', 'string', 'regex:'.Amounts::REGEX],
        ]);
        if ($data['method'] === 'cheque') {
            $this->allow($request, P::CHEQUES_RECORD);
        }

        return $this->ok(Presenter::payment($action->create($user, $data), true), 'Payment recorded.', 201);
    }

    public function show(Request $request, CustomerPayment $payment): JsonResponse
    {
        $user = $this->allow($request, ...self::VIEW);
        ArScope::assertCovers($user, $payment, true);

        return $this->ok(Presenter::payment($payment, true));
    }

    public function update(Request $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::PAYMENTS_UPDATE);
        ArScope::assertCovers($user, $payment, true);
        $data = $request->validate([
            'amount' => ['sometimes', 'string', 'regex:'.Amounts::REGEX],
            'collection_date' => ['sometimes', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'account_last4' => ['nullable', 'string', 'max:20'],
            'transfer_date' => ['nullable', 'date_format:Y-m-d'],
            'slip_file_id' => ['nullable', 'string', 'size:26'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'cheque' => ['nullable', 'array'],
            'cheque.cheque_number' => ['sometimes', 'string', 'max:30'],
            'cheque.bank_name' => ['sometimes', 'string', 'max:100'],
            'cheque.bank_branch' => ['nullable', 'string', 'max:100'],
            'cheque.cheque_date' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return $this->ok(Presenter::payment($action->update($user, $payment, $data), true), 'Payment updated.');
    }

    public function submit(Request $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::PAYMENTS_SUBMIT, P::COLLECTIONS_SUBMIT);
        ArScope::assertCovers($user, $payment, true);

        return $this->ok(Presenter::payment($action->submit($user, $payment), true), 'Payment submitted for verification.');
    }

    /**
     * Cashier verification. Bank transfers need bank_transfers.verify; cash needs customer_payments.verify_cash;
     * a cheque is accepted into pending clearance. `received_amount` records what was really received.
     */
    public function verify(Request $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->actor($request);
        ArScope::assertCovers($user, $payment, true);
        if ($payment->method === PaymentMethod::BankTransfer) {
            $this->allow($request, P::TRANSFERS_VERIFY);
        } else {
            $this->allow($request, P::PAYMENTS_VERIFY_CASH, P::COLLECTIONS_VERIFY);
        }
        $data = $request->validate(['received_amount' => ['nullable', 'string', 'regex:'.Amounts::REGEX], 'note' => ['nullable', 'string', 'max:500']]);

        return $this->ok(Presenter::payment($action->verify($user, $payment, $data['received_amount'] ?? null, $data['note'] ?? null), true), 'Payment verified.');
    }

    public function reject(ReasonRequest $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::PAYMENTS_REJECT, P::COLLECTIONS_VERIFY, P::TRANSFERS_VERIFY);
        ArScope::assertCovers($user, $payment, true);

        return $this->ok(Presenter::payment($action->reject($user, $payment, $request->reason()), true), 'Payment rejected.');
    }

    public function reverse(ReasonRequest $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::PAYMENTS_REVERSE);
        ArScope::assertCovers($user, $payment, true);

        return $this->ok(Presenter::payment($action->reverse($user, $payment, $request->reason()), true), 'Payment reversed.');
    }

    /** Status history of a payment. */
    public function events(Request $request, CustomerPayment $payment): JsonResponse
    {
        $user = $this->allow($request, ...self::VIEW);
        ArScope::assertCovers($user, $payment, true);
        $rows = DB::table('customer_payment_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.customer_payment_id', $payment->id)->orderBy('e.id')->get(['e.event', 'e.from_status', 'e.to_status', 'e.reason', 'e.created_at', 'u.name as user']);

        return $this->ok($rows->all());
    }

    // ---- allocations -----------------------------------------------------------------------------

    /** Open invoices of the payment's customer in the order a strategy would fill them. Query: strategy. */
    public function eligibleInvoices(Request $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::ALLOCATIONS_ALLOCATE, P::PAYMENTS_VIEW);
        ArScope::assertCovers($user, $payment, true);
        $plan = $action->eligible($payment, (string) $request->query('strategy', 'oldest_due_first'));

        return $this->ok(array_map(fn (array $row) => [
            'invoice_id' => DB::table('sales_invoices')->where('id', $row['invoice']->sales_invoice_id)->value('ulid'),
            'number' => $row['invoice']->number, 'due_date' => $row['invoice']->due_date->toDateString(),
            'outstanding' => $row['invoice']->outstanding(), 'allocatable' => $row['invoice']->allocatable(), 'suggested' => $row['amount'],
        ], $plan));
    }

    /** Allocate to invoices: explicit `allocations`, or an explicit `strategy` (oldest_due_first | oldest_invoice_first). */
    public function allocate(Request $request, CustomerPayment $payment, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::ALLOCATIONS_ALLOCATE);
        ArScope::assertCovers($user, $payment, true);
        $data = $request->validate([
            'strategy' => ['nullable', 'in:oldest_due_first,oldest_invoice_first'],
            'allocations' => ['required_without:strategy', 'array', 'max:100'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'string', 'size:26'],
            'allocations.*.amount' => ['required_with:allocations', 'string', 'regex:'.Amounts::REGEX],
        ]);

        return $this->ok(Presenter::payment($action->allocate($user, $payment, $data['allocations'] ?? [], $data['strategy'] ?? null), true), 'Payment allocated.');
    }

    public function releaseAllocation(ReasonRequest $request, CustomerPayment $payment, string $allocation, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::ALLOCATIONS_REVERSE);
        ArScope::assertCovers($user, $payment, true);
        $row = CustomerAllocation::query()->where('customer_payment_id', $payment->id)->where('ulid', $allocation)->firstOrFail();

        return $this->ok(Presenter::payment($action->releaseAllocation($user, $payment, $row, $request->reason()), true), 'Allocation reversed.');
    }

    // ---- receipts --------------------------------------------------------------------------------

    /** The receipt of a verified payment. A receipt keeps the payment number and content however often it is printed. */
    public function receipt(Request $request, CustomerPayment $payment): JsonResponse
    {
        $user = $this->allow($request, ...self::VIEW);
        ArScope::assertCovers($user, $payment, true);
        abort_unless(in_array($payment->status, [PaymentStatus::Verified, PaymentStatus::Reversed], true), 409, 'A receipt exists only for verified payments.');
        $organization = Organization::query()->findOrFail($payment->organization_id);
        $customer = Customer::query()->findOrFail($payment->customer_id);
        $data = Presenter::payment($payment, true);

        return $this->ok([
            'receipt_number' => $payment->number, 'void' => $payment->status === PaymentStatus::Reversed,
            'company' => ['name' => $organization->name, 'address' => trim(implode(', ', array_filter([$organization->address_line1, $organization->address_line2]))), 'phone' => $organization->phone],
            'customer' => ['code' => $customer->code, 'name' => $customer->shop_name, 'owner' => $customer->owner_name, 'address' => $customer->address_line1],
            'payment' => $data,
            'prints' => DB::table('customer_receipt_prints')->where('customer_payment_id', $payment->id)->count(),
        ]);
    }

    /** Log a print/reprint of the receipt (no financial effect). */
    public function printReceipt(Request $request, CustomerPayment $payment): JsonResponse
    {
        $user = $this->allow($request, P::PAYMENTS_VIEW, P::COLLECTIONS_VIEW);
        ArScope::assertCovers($user, $payment, true);
        abort_unless(in_array($payment->status, [PaymentStatus::Verified, PaymentStatus::Reversed], true), 409, 'A receipt exists only for verified payments.');
        $copy = DB::transaction(function () use ($payment, $user): int {
            $next = (int) DB::table('customer_receipt_prints')->where('customer_payment_id', $payment->id)->lockForUpdate()->max('copy_no') + 1;
            DB::table('customer_receipt_prints')->insert(['customer_payment_id' => $payment->id, 'copy_no' => $next, 'printed_by' => $user->getAuthIdentifier(), 'printed_at' => now()]);

            return $next;
        });

        return $this->ok(['receipt_number' => $payment->number, 'copy_no' => $copy, 'reprint' => $copy > 1]);
    }

    // ---- cheques ---------------------------------------------------------------------------------

    /** Cheques. Filters: status, customer_id. */
    public function cheques(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::CHEQUES_VIEW);
        $page = ListQuery::for(CustomerCheque::query()->whereIn('customer_payment_id', ArScope::documents($user, CustomerPayment::query(), true)->select('id')), $request)
            ->searchUsing(fn (Builder $q, string $t) => $q->where(fn (Builder $w) => $w->where('cheque_number', 'like', '%'.addcslashes($t, '%_\\').'%')->orWhere('bank_name', 'like', '%'.addcslashes($t, '%_\\').'%')))
            ->filters([
                'status' => fn (Builder $q, string $v) => $q->where('status', $v),
                'customer_id' => fn (Builder $q, string $v) => $q->whereIn('customer_id', Customer::query()->select('id')->where('ulid', $v)),
            ])
            ->sorts(['created_at' => 'created_at', 'cheque_date' => 'cheque_date', 'amount' => 'amount'], ['-created_at'])->paginate();

        return $this->page($page, fn (CustomerCheque $c) => Presenter::cheque($c));
    }

    public function showCheque(Request $request, CustomerCheque $cheque): JsonResponse
    {
        $user = $this->allow($request, P::CHEQUES_VIEW);
        ArScope::assertCovers($user, $cheque->payment()->firstOrFail(), true);

        return $this->ok(Presenter::cheque($cheque));
    }

    public function updateCheque(Request $request, CustomerCheque $cheque, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::CHEQUES_RECORD);
        ArScope::assertCovers($user, $cheque->payment()->firstOrFail(), true);
        $data = $request->validate([
            'cheque_number' => ['sometimes', 'string', 'max:30'], 'bank_name' => ['sometimes', 'string', 'max:100'],
            'bank_branch' => ['nullable', 'string', 'max:100'], 'cheque_date' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        return $this->ok(Presenter::cheque($action->updateCheque($user, $cheque, $data)), 'Cheque updated.');
    }

    public function depositCheque(Request $request, CustomerCheque $cheque, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::CHEQUES_DEPOSIT);
        ArScope::assertCovers($user, $cheque->payment()->firstOrFail(), true);
        $data = $request->validate(['deposit_account' => ['required', 'string', 'max:100'], 'deposit_reference' => ['nullable', 'string', 'max:100'], 'deposited_on' => ['required', 'date_format:Y-m-d']]);

        return $this->ok(Presenter::cheque($action->depositCheque($user, $cheque, $data['deposit_account'], $data['deposit_reference'] ?? null, $data['deposited_on'])), 'Cheque deposit recorded.');
    }

    /** Record clearance: this is when the customer's receivable is reduced. */
    public function clearCheque(Request $request, CustomerCheque $cheque, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::CHEQUES_CLEAR);
        ArScope::assertCovers($user, $cheque->payment()->firstOrFail(), true);
        $data = $request->validate(['cleared_on' => ['required', 'date_format:Y-m-d']]);

        return $this->ok(Presenter::cheque($action->clearCheque($user, $cheque, $data['cleared_on'])), 'Cheque cleared.');
    }

    public function dishonourCheque(Request $request, CustomerCheque $cheque, ManageCustomerPayments $action): JsonResponse
    {
        $user = $this->allow($request, P::CHEQUES_DISHONOUR);
        ArScope::assertCovers($user, $cheque->payment()->firstOrFail(), true);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500'], 'dishonoured_on' => ['required', 'date_format:Y-m-d']]);

        return $this->ok(Presenter::cheque($action->dishonourCheque($user, $cheque, $data['reason'], $data['dishonoured_on'])), 'Cheque dishonour recorded.');
    }

    // ---- discrepancies ---------------------------------------------------------------------------

    public function discrepancies(Request $request): JsonResponse
    {
        $user = $this->allow($request, P::COLLECTIONS_VIEW, P::COLLECTIONS_VERIFY, P::COLLECTIONS_APPROVE_DISCREPANCY);
        $query = CollectionDiscrepancy::query()->whereIn('customer_payment_id', ArScope::documents($user, CustomerPayment::query(), true)->select('id'));
        $page = ListQuery::for($query, $request)->filters(['status' => fn (Builder $q, string $v) => $q->where('status', $v)])->sorts(['created_at' => 'created_at'], ['-created_at'])->paginate();

        return $this->page($page, fn (CollectionDiscrepancy $d) => Presenter::discrepancy($d));
    }

    public function resolveDiscrepancy(ReasonRequest $request, CollectionDiscrepancy $discrepancy, ManageCustomerAdjustments $action): JsonResponse
    {
        $user = $this->allow($request, P::COLLECTIONS_APPROVE_DISCREPANCY);
        $payment = CustomerPayment::query()->findOrFail($discrepancy->customer_payment_id);
        ArScope::assertCovers($user, $payment, true);

        return $this->ok(Presenter::discrepancy($action->resolveDiscrepancy($user, $discrepancy, $request->reason())), 'Discrepancy resolved.');
    }
}
