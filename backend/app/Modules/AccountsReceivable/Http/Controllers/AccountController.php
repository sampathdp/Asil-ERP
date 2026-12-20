<?php

namespace App\Modules\AccountsReceivable\Http\Controllers;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions as P;
use App\Modules\AccountsReceivable\Http\Presenter;
use App\Modules\AccountsReceivable\Models\ReceivableEntry;
use App\Modules\AccountsReceivable\Services\ArScope;
use App\Modules\AccountsReceivable\Services\ReceivableReports;
use App\Modules\Customers\Models\Customer;
use App\Modules\Inventory\Services\BusinessDates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customer receivable accounts: balances, transactions, outstanding invoices, statements, ageing.
 */
class AccountController extends ArController
{
    /** Receivables dashboard. */
    public function dashboard(Request $request, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::VIEW);

        return $this->ok($reports->dashboard($user));
    }

    /**
     * Customer receivable accounts with balance, overdue and available credit.
     * Filters: search, representative_id, has_balance.
     */
    public function index(Request $request, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::VIEW);
        $rows = $reports->accounts($user, $request->only(['search', 'representative_id', 'has_balance']));
        $perPage = max(1, min((int) $request->integer('per_page', 25), 100));
        $page = max(1, (int) $request->integer('page', 1));

        return new JsonResponse([
            'success' => true,
            'data' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'meta' => ['pagination' => ['current_page' => $page, 'per_page' => $perPage, 'total' => count($rows), 'last_page' => max(1, (int) ceil(count($rows) / $perPage)), 'from' => count($rows) === 0 ? null : ($page - 1) * $perPage + 1, 'to' => min(count($rows), $page * $perPage)]],
        ]);
    }

    public function show(Request $request, Customer $customer, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::VIEW);
        $this->covers($request, $customer);
        $rows = $reports->accounts($user, []);
        $row = collect($rows)->firstWhere('customer_id', $customer->ulid);

        return $this->ok($row);
    }

    /** Ledger entries with running balance. Filters: date_from, date_to. */
    public function transactions(Request $request, Customer $customer, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::VIEW_DETAILS);
        $this->covers($request, $customer);
        $from = (string) $request->query('date_from', '2000-01-01');
        $to = (string) $request->query('date_to', BusinessDates::today($user->organizationId()));
        $statement = $reports->statement($user, $customer->id, $from, $to, 'all');

        return $this->ok($statement);
    }

    /** Receivable invoices of the customer. Filter: status (open|paid|overdue|partially_paid|unpaid|disputed). */
    public function invoices(Request $request, Customer $customer, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::VIEW);
        $this->covers($request, $customer);
        $filters = ['customer_id' => $customer->ulid] + $request->only(['status', 'as_of']);

        return $this->ok($reports->invoiceRows($user, $filters));
    }

    /** Customer statement. Query: date_from, date_to, mode (all|outstanding). */
    public function statement(Request $request, Customer $customer, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::STATEMENTS_VIEW);
        $this->covers($request, $customer);
        $request->validate(['date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'], 'mode' => ['nullable', 'in:all,outstanding']]);
        $to = (string) $request->query('date_to', BusinessDates::today($user->organizationId()));
        $from = (string) $request->query('date_from', substr($to, 0, 8).'01');

        return $this->ok($reports->statement($user, $customer->id, $from, $to, (string) $request->query('mode', 'all')));
    }

    public function ageing(Request $request, Customer $customer, ReceivableReports $reports): JsonResponse
    {
        $user = $this->allow($request, P::VIEW);
        $this->covers($request, $customer);
        $request->validate(['as_of' => ['nullable', 'date_format:Y-m-d']]);

        return $this->ok($reports->ageing($user, ['customer_id' => $customer->ulid] + $request->only(['as_of'])));
    }

    /** Raw ledger entries of the customer (newest first). */
    public function entries(Request $request, Customer $customer): JsonResponse
    {
        $this->allow($request, P::VIEW_DETAILS);
        $this->covers($request, $customer);
        $page = ReceivableEntry::query()->where('customer_id', $customer->id)->orderByDesc('id')->paginate(min((int) $request->integer('per_page', 25), 100));

        return $this->page($page, fn (ReceivableEntry $e) => Presenter::entry($e));
    }

    private function covers(Request $request, Customer $customer): void
    {
        abort_unless(ArScope::coversCustomer($this->actor($request), $customer), 404);
    }
}
