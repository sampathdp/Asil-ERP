<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Enums\LedgerDirection;
use App\Modules\Suppliers\Enums\LedgerEntryType;
use App\Modules\Suppliers\Enums\SupplierAccountStatus;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use Brick\Money\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of supplier_ledger_entries.
 *
 * Purchasing posts purchase invoices, payments and credit notes here (later
 * stages); nothing else may insert entries. Each post:
 *  - is refused unless its entry type is enabled in configuration, so Stage 2.2
 *    cannot create transactions that have no real source document;
 *  - names its source document (type + id), and a document can post a given
 *    entry type once (database unique key), however often it is retried;
 *  - is in the account currency (no implicit conversion);
 *  - runs under the account's row lock and is audited in the same transaction.
 * Entries are immutable. A mistake is undone with reverse().
 *
 * Direction follows the payables convention (see LedgerEntryType): a credit
 * increases what is owed to the supplier.
 */
final class SupplierLedger
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return list<LedgerEntryType>
     */
    public function enabledEntryTypes(): array
    {
        $enabled = [];
        foreach ((array) config('erp.suppliers.ledger.enabled_entry_types', []) as $value) {
            $type = LedgerEntryType::tryFrom((string) $value);
            if ($type !== null) {
                $enabled[] = $type;
            }
        }

        return $enabled;
    }

    /**
     * @throws BusinessRuleViolation
     */
    public function post(
        SupplierAccount $account,
        LedgerEntryType $type,
        Money $amount,
        string $sourceType,
        int $sourceId,
        CarbonInterface $entryDate,
        ?OrganizationMember $actor = null,
        ?string $sourceReference = null,
        ?string $description = null,
    ): SupplierLedgerEntry {
        if ($type === LedgerEntryType::Reversal) {
            throw new BusinessRuleViolation('Use reverse() to reverse an entry.', 'LEDGER_USE_REVERSE');
        }

        $direction = $type->direction();
        if ($direction === null) {
            throw new BusinessRuleViolation('This entry type has no direction.', 'LEDGER_ENTRY_TYPE_INVALID');
        }

        return $this->write($account, $type, $direction, $amount, $sourceType, $sourceId, $entryDate, $actor, $sourceReference, $description, null);
    }

    /**
     * Posts the exact opposite of an entry. An entry can be reversed once.
     *
     * @throws BusinessRuleViolation
     */
    public function reverse(
        SupplierLedgerEntry $entry,
        string $sourceType,
        int $sourceId,
        CarbonInterface $entryDate,
        ?OrganizationMember $actor = null,
        ?string $description = null,
    ): SupplierLedgerEntry {
        return DB::transaction(function () use ($entry, $sourceType, $sourceId, $entryDate, $actor, $description): SupplierLedgerEntry {
            $account = SupplierAccount::query()->lockForUpdate()->findOrFail($entry->supplier_account_id);

            if ($entry->entry_type === LedgerEntryType::Reversal) {
                throw new BusinessRuleViolation('A reversal cannot be reversed; post a new entry instead.', 'LEDGER_ENTRY_NOT_REVERSIBLE');
            }
            if (SupplierLedgerEntry::query()->where('reverses_entry_id', $entry->id)->exists()) {
                throw new BusinessRuleViolation('This entry has already been reversed.', 'LEDGER_ENTRY_ALREADY_REVERSED', status: 409);
            }

            return $this->write(
                $account, LedgerEntryType::Reversal, $entry->direction->opposite(), $entry->amount,
                $sourceType, $sourceId, $entryDate, $actor, null, $description, $entry,
            );
        });
    }

    private function write(
        SupplierAccount $account,
        LedgerEntryType $type,
        LedgerDirection $direction,
        Money $amount,
        string $sourceType,
        int $sourceId,
        CarbonInterface $entryDate,
        ?OrganizationMember $actor,
        ?string $sourceReference,
        ?string $description,
        ?SupplierLedgerEntry $reverses,
    ): SupplierLedgerEntry {
        if (! in_array($type, $this->enabledEntryTypes(), true)) {
            throw new BusinessRuleViolation(
                "{$type->label()} entries cannot be posted yet: the module that owns the source document has not enabled them.",
                'LEDGER_ENTRY_TYPE_NOT_ENABLED',
            );
        }

        if ($sourceType === '' || $sourceId <= 0) {
            throw new BusinessRuleViolation('A ledger entry must name its source document.', 'LEDGER_SOURCE_REQUIRED');
        }
        if (! $amount->isPositive()) {
            throw new BusinessRuleViolation('The amount must be greater than zero.', 'LEDGER_AMOUNT_INVALID');
        }

        return DB::transaction(function () use (
            $account, $type, $direction, $amount, $sourceType, $sourceId, $entryDate, $actor, $sourceReference, $description, $reverses,
        ): SupplierLedgerEntry {
            $account = SupplierAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($amount->getCurrency()->getCurrencyCode() !== $account->currency_code) {
                throw new BusinessRuleViolation(
                    "The account is in {$account->currency_code}; entries in another currency are not accepted.",
                    'LEDGER_CURRENCY_MISMATCH',
                );
            }
            if ($account->status === SupplierAccountStatus::Pending) {
                throw new BusinessRuleViolation('The supplier has not been activated yet, so nothing can be posted.', 'SUPPLIER_ACCOUNT_NOT_OPEN');
            }
            if ($account->status === SupplierAccountStatus::Suspended && $type->isNewLiability()) {
                throw new BusinessRuleViolation('The supplier is inactive: new payables cannot be posted.', 'SUPPLIER_ACCOUNT_SUSPENDED');
            }

            $duplicate = SupplierLedgerEntry::query()
                ->where('organization_id', $account->organization_id)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('entry_type', $type)
                ->exists();
            if ($duplicate) {
                throw new BusinessRuleViolation('This source document has already been posted.', 'LEDGER_DUPLICATE_SOURCE', status: 409);
            }

            $entry = new SupplierLedgerEntry([
                'organization_id' => $account->organization_id,
                'supplier_account_id' => $account->id,
                'entry_type' => $type,
                'direction' => $direction,
                'amount' => $amount,
                'currency_code' => $account->currency_code,
                'entry_date' => $entryDate->toDateString(),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_reference' => $sourceReference,
                'reverses_entry_id' => $reverses?->id,
                'description' => $description,
                'posted_by' => $actor === null ? null : (int) $actor->getAuthIdentifier(),
            ]);
            $entry->save();

            $supplier = Supplier::query()->findOrFail($account->supplier_id);
            $this->audit->record('supplier_ledger.posted', 'suppliers', $supplier, [], [
                'entry_type' => $type->value,
                'direction' => $direction->value,
                'amount' => Amounts::toJson($amount),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reverses' => $reverses?->ulid,
            ], ['entry' => $entry->ulid], $actor === null ? null : (int) $actor->getAuthIdentifier());

            return $entry;
        });
    }
}
