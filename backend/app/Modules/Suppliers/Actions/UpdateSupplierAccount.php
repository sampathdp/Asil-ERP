<?php

namespace App\Modules\Suppliers\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;
use Illuminate\Support\Facades\DB;

/**
 * The only editable part of a supplier account: its internal notes. Currency,
 * reference and status follow the supplier; balances are derived from the
 * ledger and cannot be written at all.
 */
final class UpdateSupplierAccount
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(SupplierAccount $account, ?string $internalNotes): SupplierAccount
    {
        return DB::transaction(function () use ($account, $internalNotes): SupplierAccount {
            $supplier = Supplier::query()->lockForUpdate()->findOrFail($account->supplier_id);
            $account = SupplierAccount::query()->lockForUpdate()->findOrFail($account->id);

            $account->internal_notes = $internalNotes !== null && trim($internalNotes) !== '' ? trim($internalNotes) : null;
            $account->save();

            $changes = $account->getChanges();
            unset($changes['updated_at']);
            if ($changes !== []) {
                $this->audit->record('supplier_account.updated', 'suppliers', $supplier, ['internal_notes' => $account->getPrevious()['internal_notes'] ?? null], ['internal_notes' => $account->internal_notes], ['account' => $account->ulid]);
            }

            return $account->refresh();
        });
    }
}
