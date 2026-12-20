<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Actions\UpdateSupplierAccount;
use App\Modules\Suppliers\Http\Requests\UpdateSupplierAccountRequest;
use App\Modules\Suppliers\Http\Resources\SupplierAccountResource;
use App\Modules\Suppliers\Http\Resources\SupplierBalanceResource;
use App\Modules\Suppliers\Http\Resources\SupplierLedgerEntryResource;
use App\Modules\Suppliers\Http\Resources\SupplierStatementResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Services\SupplierBalances;
use App\Modules\Suppliers\Services\SupplierTermsResolver;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The supplier's payables account. Read-only apart from the internal notes:
 * there is no endpoint that writes a balance or an entry (entries are posted
 * by purchasing through SupplierLedger, once that stage enables them).
 */
class SupplierAccountController extends Controller
{
    private const NOT_AVAILABLE = 'Supplier balances become available when purchasing (Stage 2.3) starts posting invoices and payments. Nothing has been posted yet.';

    /**
     * The supplier's account (created when the supplier is approved).
     */
    public function show(Supplier $supplier): SupplierAccountResource
    {
        Gate::authorize('viewAccount', $supplier);

        return SupplierAccountResource::make($this->account($supplier));
    }

    /**
     * Edit the account's internal notes. Balances cannot be edited.
     */
    public function update(UpdateSupplierAccountRequest $request, Supplier $supplier, UpdateSupplierAccount $action): SupplierAccountResource
    {
        Gate::authorize('manageAccount', $supplier);

        $account = $action->handle($this->account($supplier), $request->validated('internal_notes'));

        return SupplierAccountResource::make($account)->withMessage('Account notes saved.');
    }

    /**
     * Balance, outstanding payable and outstanding invoices. Where the figures do not exist yet
     * `available` is false and amounts are null (never a fake zero).
     */
    public function balance(Request $request, Supplier $supplier, SupplierBalances $balances, SupplierTermsResolver $terms): SupplierBalanceResource
    {
        Gate::authorize('viewAccount', $supplier);
        abort_unless($request->user()?->can(P::VIEW_BALANCES), 403);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $account = $this->account($supplier);
        $available = $balances->available($account);

        $balance = $available ? $balances->balance($account) : null;
        $creditLimit = $user->can(P::VIEW_TERMS) ? $terms->current($supplier)?->credit_limit : null;

        return SupplierBalanceResource::make([
            'available' => $available,
            'currency_code' => $account->currency_code,
            'unavailable_reason' => $available ? null : self::NOT_AVAILABLE,
            'balance' => Amounts::toJson($balance),
            'outstanding_payable' => $balance === null ? null : Amounts::toJson($balance->isPositive() ? $balance : $balance->multipliedBy(0)),
            'credit_limit' => Amounts::toJson($creditLimit),
            'outstanding_invoices' => [
                'available' => false,
                'items' => [],
                'unavailable_reason' => 'Outstanding invoices are tracked once purchase invoices exist (Stage 2.3).',
            ],
        ]);
    }

    /**
     * Ledger entries of the account (newest first). `meta.available` is false until entries can exist.
     * Filters: from, to (YYYY-MM-DD).
     */
    public function transactions(Request $request, Supplier $supplier, SupplierBalances $balances): AnonymousResourceCollection
    {
        Gate::authorize('viewTransactions', $supplier);

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $account = $this->account($supplier);
        $perPage = max(1, min((int) ($validated['per_page'] ?? config('erp.pagination.default_per_page')), (int) config('erp.pagination.max_per_page')));
        $page = $balances->transactions($account, $validated['from'] ?? null, $validated['to'] ?? null, $perPage);

        return SupplierLedgerEntryResource::collection($page)->additional(['meta' => [
            'available' => $balances->available($account),
            'unavailable_reason' => $balances->available($account) ? null : self::NOT_AVAILABLE,
        ]]);
    }

    /**
     * Statement for a period: opening balance, entries with a running balance, closing balance.
     * Parameters: from, to (YYYY-MM-DD, required).
     */
    public function statement(Request $request, Supplier $supplier, SupplierBalances $balances): SupplierStatementResource
    {
        Gate::authorize('viewTransactions', $supplier);
        abort_unless($request->user()?->can(P::VIEW_BALANCES), 403);

        $validated = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $account = $this->account($supplier);

        if (! $balances->available($account)) {
            return SupplierStatementResource::make([
                'available' => false,
                'unavailable_reason' => self::NOT_AVAILABLE,
                'currency_code' => $account->currency_code,
                'from' => $validated['from'],
                'to' => $validated['to'],
                'opening_balance' => null,
                'closing_balance' => null,
                'lines' => [],
            ]);
        }

        $statement = $balances->statement($account, $validated['from'], $validated['to']);

        return SupplierStatementResource::make([
            'available' => true,
            'unavailable_reason' => null,
            'currency_code' => $account->currency_code,
            'from' => $validated['from'],
            'to' => $validated['to'],
            'opening_balance' => Amounts::toJson($statement['opening']),
            'closing_balance' => Amounts::toJson($statement['closing']),
            'lines' => array_map(fn (array $line): array => [
                'entry' => SupplierLedgerEntryResource::make($line['entry'])->resolve($request),
                'running_balance' => Amounts::toJson($line['running']),
            ], $statement['lines']),
        ]);
    }

    private function account(Supplier $supplier): SupplierAccount
    {
        $account = SupplierAccount::query()->where('supplier_id', $supplier->id)->first();
        abort_if($account === null, 404, 'The account is created when the supplier is approved.');

        return $account;
    }
}
