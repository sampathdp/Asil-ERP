<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Enums\SupplierAccountStatus;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;

/**
 * Creates and keeps in step the supplier's payables account. Callers run it
 * inside the transaction that changes the supplier (and hold its row lock).
 */
final class SupplierAccounts
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The account is created when the supplier is approved, in the currency of
     * its terms; its reference is the supplier code.
     */
    public function ensureFor(Supplier $supplier, string $currencyCode): SupplierAccount
    {
        $account = SupplierAccount::query()->where('supplier_id', $supplier->id)->lockForUpdate()->first();

        if ($account !== null) {
            return $account;
        }

        $account = new SupplierAccount([
            'organization_id' => $supplier->organization_id,
            'supplier_id' => $supplier->id,
            'account_reference' => $supplier->code,
            'currency_code' => $currencyCode,
            'status' => $this->statusFor($supplier),
        ]);
        $account->save();

        $this->audit->record('supplier_account.created', 'suppliers', $supplier, [], [
            'account_reference' => $account->account_reference,
            'currency_code' => $account->currency_code,
            'status' => $account->status,
        ], ['account' => $account->ulid]);

        return $account;
    }

    /**
     * Follows the supplier lifecycle: pending until first activated, open
     * while active, suspended while inactive.
     */
    public function syncStatus(Supplier $supplier): void
    {
        $account = SupplierAccount::query()->where('supplier_id', $supplier->id)->lockForUpdate()->first();
        if ($account === null) {
            return;
        }

        $status = $this->statusFor($supplier, $account->status);
        if ($status === $account->status) {
            return;
        }

        $account->status = $status;
        $account->save();
        $this->audit->recordUpdate('supplier_account.status_changed', 'suppliers', $account);
    }

    /**
     * The terms currency is the account currency. It can follow a terms change
     * only while the account has no entries; afterwards the currency is fixed.
     *
     * @throws BusinessRuleViolation
     */
    public function changeCurrency(Supplier $supplier, string $currencyCode): void
    {
        $account = SupplierAccount::query()->where('supplier_id', $supplier->id)->lockForUpdate()->first();
        if ($account === null || $account->currency_code === $currencyCode) {
            return;
        }

        if ($account->entries()->exists()) {
            throw new BusinessRuleViolation(
                'The supplier account already has transactions, so its currency cannot change.',
                'SUPPLIER_ACCOUNT_CURRENCY_LOCKED',
                ['currency_code' => ["The account currency is fixed at {$account->currency_code} once it has transactions."]],
            );
        }

        $previous = $account->currency_code;
        $account->currency_code = $currencyCode;
        $account->save();
        $this->audit->record('supplier_account.currency_changed', 'suppliers', $supplier, ['currency_code' => $previous], ['currency_code' => $currencyCode], ['account' => $account->ulid]);
    }

    private function statusFor(Supplier $supplier, ?SupplierAccountStatus $current = null): SupplierAccountStatus
    {
        return match ($supplier->status) {
            SupplierStatus::Active => SupplierAccountStatus::Open,
            SupplierStatus::Inactive => SupplierAccountStatus::Suspended,
            // Draft/pending/approved/rejected: a suspended account stays suspended.
            default => $current ?? SupplierAccountStatus::Pending,
        };
    }
}
