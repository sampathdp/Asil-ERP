<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierBankAccount;
use Illuminate\Support\Facades\DB;

/**
 * Supplier bank details. Full account numbers and IBANs are never written to
 * the audit log: events carry the masked number and which fields changed.
 */
final class ManageSupplierBankAccounts
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  validated input (account_number required)
     */
    public function create(Supplier $supplier, array $data, bool $makeDefault): SupplierBankAccount
    {
        return DB::transaction(function () use ($supplier, $data, $makeDefault): SupplierBankAccount {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($supplier->id);

            $account = new SupplierBankAccount($this->attributes($data));
            $account->supplier_id = $supplier->id;
            $account->account_number_last4 = $this->last4((string) $data['account_number']);
            $hasDefault = $supplier->bankAccounts()->where('is_default', true)->where('is_active', true)->exists();
            $account->is_default = false;
            $account->is_active = true;
            $account->save();

            if ($makeDefault || ! $hasDefault) {
                $this->makeDefault($supplier, $account);
            }

            $this->audit->record('supplier_bank_account.created', 'suppliers', $supplier, [], $this->summary($account), ['bank_account' => $account->ulid]);

            return $account->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  account_number / iban are optional: absent = keep
     */
    public function update(SupplierBankAccount $account, array $data): SupplierBankAccount
    {
        return DB::transaction(function () use ($account, $data): SupplierBankAccount {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($account->supplier_id);
            $account = SupplierBankAccount::query()->lockForUpdate()->findOrFail($account->id);
            $before = $this->summary($account);

            $account->fill($this->attributes($data, keepSecrets: true));
            if (isset($data['account_number']) && $data['account_number'] !== '') {
                $account->account_number_last4 = $this->last4((string) $data['account_number']);
            }
            $changedSecrets = array_values(array_filter(
                ['account_number', 'iban'],
                fn (string $field): bool => $account->isDirty($field),
            ));
            $account->save();

            $this->audit->record('supplier_bank_account.updated', 'suppliers', $supplier, $before, $this->summary($account), [
                'bank_account' => $account->ulid,
                'secret_fields_changed' => $changedSecrets,
            ]);

            return $account->refresh();
        });
    }

    public function setDefault(SupplierBankAccount $account): SupplierBankAccount
    {
        return DB::transaction(function () use ($account): SupplierBankAccount {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($account->supplier_id);
            $account = SupplierBankAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (! $account->is_active) {
                throw new BusinessRuleViolation('An inactive bank account cannot be the default.', 'BANK_ACCOUNT_INACTIVE');
            }

            $this->makeDefault($supplier, $account);
            $this->audit->record('supplier_bank_account.default_changed', 'suppliers', $supplier, [], ['bank_account' => $this->summary($account)], ['bank_account' => $account->ulid]);

            return $account->refresh();
        });
    }

    public function setActive(SupplierBankAccount $account, bool $active): SupplierBankAccount
    {
        return DB::transaction(function () use ($account, $active): SupplierBankAccount {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($account->supplier_id);
            $account = SupplierBankAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($account->is_active === $active) {
                return $account;
            }

            $account->is_active = $active;
            if (! $active) {
                $account->is_default = false;
            }
            $account->save();

            $this->audit->record(
                $active ? 'supplier_bank_account.activated' : 'supplier_bank_account.deactivated',
                'suppliers', $supplier, [], $this->summary($account), ['bank_account' => $account->ulid],
            );

            return $account->refresh();
        });
    }

    private function makeDefault(Supplier $supplier, SupplierBankAccount $account): void
    {
        // Clear first: the unique index allows one active default per supplier.
        $supplier->bankAccounts()->where('is_default', true)->where('id', '!=', $account->id)->update(['is_default' => false]);
        $account->is_default = true;
        $account->save();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, bool $keepSecrets = false): array
    {
        $attributes = [];
        foreach (['account_name', 'bank_name', 'branch_name', 'swift_code', 'currency_code', 'notes'] as $field) {
            $value = $data[$field] ?? null;
            $attributes[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }
        foreach (['account_number', 'iban'] as $field) {
            $value = $data[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $attributes[$field] = preg_replace('/\s+/', '', trim($value));
            } elseif (! $keepSecrets) {
                $attributes[$field] = null;
            }
        }
        if (isset($attributes['swift_code'])) {
            $attributes['swift_code'] = strtoupper($attributes['swift_code']);
        }

        return $attributes;
    }

    private function last4(string $number): string
    {
        $clean = (string) preg_replace('/\s+/', '', $number);

        return substr($clean, -4);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(SupplierBankAccount $account): array
    {
        return [
            'account_name' => $account->account_name,
            'bank_name' => $account->bank_name,
            'branch_name' => $account->branch_name,
            'account_number' => $account->maskedAccountNumber(),
            'swift_code' => $account->swift_code,
            'currency_code' => $account->currency_code,
            'is_default' => $account->is_default,
            'is_active' => $account->is_active,
        ];
    }
}
