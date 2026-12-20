<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Suppliers\Actions\ManageSupplierBankAccounts;
use App\Modules\Suppliers\Http\Requests\SupplierBankAccountRequest;
use App\Modules\Suppliers\Http\Resources\SupplierBankAccountResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierBankAccount;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Supplier bank details. Every endpoint needs suppliers.view_bank_details (read)
 * or suppliers.manage_bank_details (write): there is no masked read-only path
 * for other users, because they have no reason to reach this resource at all.
 */
class SupplierBankAccountController extends Controller
{
    /**
     * List the supplier's bank accounts.
     */
    public function index(Supplier $supplier): AnonymousResourceCollection
    {
        Gate::authorize('viewBankDetails', $supplier);

        return SupplierBankAccountResource::collection(
            $supplier->bankAccounts()->orderByDesc('is_default')->orderByDesc('is_active')->orderBy('bank_name')->orderBy('id')->get(),
        );
    }

    /**
     * Add a bank account. The first one becomes the default.
     */
    public function store(SupplierBankAccountRequest $request, Supplier $supplier, ManageSupplierBankAccounts $action): SupplierBankAccountResource
    {
        Gate::authorize('manageBankDetails', $supplier);

        $account = $action->create($supplier, $request->validated(), (bool) $request->boolean('is_default'));

        return SupplierBankAccountResource::make($account)->withMessage('Bank account added.');
    }

    /**
     * Edit a bank account. Leave account_number / iban out to keep the stored values.
     */
    public function update(SupplierBankAccountRequest $request, Supplier $supplier, SupplierBankAccount $bankAccount, ManageSupplierBankAccounts $action): SupplierBankAccountResource
    {
        Gate::authorize('manageBankDetails', $supplier);

        return SupplierBankAccountResource::make($action->update($bankAccount, $request->validated()))->withMessage('Bank account updated.');
    }

    /**
     * Make an active account the default.
     */
    public function makeDefault(Supplier $supplier, SupplierBankAccount $bankAccount, ManageSupplierBankAccounts $action): SupplierBankAccountResource
    {
        Gate::authorize('manageBankDetails', $supplier);

        return SupplierBankAccountResource::make($action->setDefault($bankAccount))->withMessage('Default bank account changed.');
    }

    public function activate(Supplier $supplier, SupplierBankAccount $bankAccount, ManageSupplierBankAccounts $action): SupplierBankAccountResource
    {
        Gate::authorize('manageBankDetails', $supplier);

        return SupplierBankAccountResource::make($action->setActive($bankAccount, true))->withMessage('Bank account activated.');
    }

    public function deactivate(Supplier $supplier, SupplierBankAccount $bankAccount, ManageSupplierBankAccounts $action): SupplierBankAccountResource
    {
        Gate::authorize('manageBankDetails', $supplier);

        return SupplierBankAccountResource::make($action->setActive($bankAccount, false))->withMessage('Bank account deactivated.');
    }
}
