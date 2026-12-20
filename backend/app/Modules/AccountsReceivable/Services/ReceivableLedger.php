<?php

namespace App\Modules\AccountsReceivable\Services;

use App\Modules\AccountsReceivable\Contracts\ReceivablesJournal;
use App\Modules\AccountsReceivable\Enums\Direction;
use App\Modules\AccountsReceivable\Enums\EntryType;
use App\Modules\AccountsReceivable\Models\ReceivableAccount;
use App\Modules\AccountsReceivable\Models\ReceivableEntry;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Customers\Models\Customer;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ONLY writer of customer_receivable_entries (the customer subledger).
 *
 * Every financial event (invoice, credit note, verified payment, approved
 * adjustment, reversal) comes through post() or reverse(). Each post:
 *  - runs under the account row lock, so a customer's entries are serialised;
 *  - names its source document, which can post a given entry type once
 *    (database unique key) however often a request is retried;
 *  - is in the account currency (no implicit conversion);
 *  - is audited in the same transaction and offered to the journal contract.
 * Entries are immutable. A mistake is undone by reverse() (opposite entry,
 * once per entry). Balances are always derived from the entries.
 */
final class ReceivableLedger
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ReceivablesJournal $journal,
    ) {}

    /** Finds or creates the customer's account (idempotent; the customer row is the lock). */
    public function accountFor(Customer $customer): ReceivableAccount
    {
        return DB::transaction(function () use ($customer): ReceivableAccount {
            $existing = ReceivableAccount::query()->where('customer_id', $customer->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            DB::table('customer_receivable_accounts')->insertOrIgnore([
                'ulid' => (string) Str::ulid(),
                'organization_id' => $customer->organization_id,
                'customer_id' => $customer->id,
                'currency_code' => $customer->currency_code,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ReceivableAccount::query()->where('customer_id', $customer->id)->firstOrFail();
        });
    }

    /**
     * @param  array{number?: string|null, due_date?: string|null, description?: string|null, sales_representative_id?: int|null, branch_id?: int|null, posting_date?: string|null}  $meta
     *
     * @throws BusinessRuleViolation
     */
    public function post(
        Customer $customer,
        EntryType $type,
        string $amount,
        string $currency,
        string $sourceType,
        int $sourceId,
        CarbonInterface $entryDate,
        ?OrganizationMember $actor = null,
        array $meta = [],
    ): ReceivableEntry {
        $direction = $type->direction();
        if ($direction === null) {
            throw new BusinessRuleViolation('Use reverse() to reverse an entry.', 'LEDGER_USE_REVERSE');
        }

        return $this->write($customer, $type, $direction, $amount, $currency, $sourceType, $sourceId, $entryDate, $actor, $meta, null);
    }

    /**
     * Posts the exact opposite of an entry; an entry is reversed once.
     *
     * @throws BusinessRuleViolation
     */
    public function reverse(
        ReceivableEntry $entry,
        string $sourceType,
        int $sourceId,
        CarbonInterface $entryDate,
        ?OrganizationMember $actor = null,
        ?string $description = null,
    ): ReceivableEntry {
        return DB::transaction(function () use ($entry, $sourceType, $sourceId, $entryDate, $actor, $description): ReceivableEntry {
            $customer = Customer::query()->findOrFail($entry->customer_id);
            DB::table('customer_receivable_accounts')->where('id', $entry->receivable_account_id)->lockForUpdate()->first();

            if ($entry->entry_type === EntryType::Reversal) {
                throw new BusinessRuleViolation('A reversal cannot be reversed; post a new entry instead.', 'LEDGER_ENTRY_NOT_REVERSIBLE');
            }
            if (ReceivableEntry::query()->where('reverses_entry_id', $entry->id)->exists()) {
                throw new BusinessRuleViolation('This entry has already been reversed.', 'LEDGER_ENTRY_ALREADY_REVERSED', status: 409);
            }

            return $this->write(
                $customer, EntryType::Reversal, $entry->direction->opposite(), $entry->amount, $entry->currency_code,
                $sourceType, $sourceId, $entryDate, $actor,
                ['number' => $entry->number, 'description' => $description, 'sales_representative_id' => $entry->sales_representative_id, 'branch_id' => $entry->branch_id],
                $entry,
            );
        });
    }

    /** Net amount owed by the customer: debits minus credits (negative = customer credit). */
    public function balance(int $customerId, ?string $asOf = null): string
    {
        $row = DB::table('customer_receivable_entries')
            ->where('customer_id', $customerId)
            ->when($asOf !== null, fn ($q) => $q->where('posting_date', '<=', $asOf))
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount ELSE -amount END), 0) AS balance")
            ->first();

        return (string) BigDecimal::of((string) $row->balance)->toScale(4);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function write(
        Customer $customer,
        EntryType $type,
        Direction $direction,
        string $amount,
        string $currency,
        string $sourceType,
        int $sourceId,
        CarbonInterface $entryDate,
        ?OrganizationMember $actor,
        array $meta,
        ?ReceivableEntry $reverses,
    ): ReceivableEntry {
        if ($sourceType === '' || $sourceId <= 0) {
            throw new BusinessRuleViolation('A ledger entry must name its source document.', 'LEDGER_SOURCE_REQUIRED');
        }
        if (! BigDecimal::of($amount)->isPositive()) {
            throw new BusinessRuleViolation('The amount must be greater than zero.', 'LEDGER_AMOUNT_INVALID');
        }

        return DB::transaction(function () use ($customer, $type, $direction, $amount, $currency, $sourceType, $sourceId, $entryDate, $actor, $meta, $reverses): ReceivableEntry {
            $account = $this->accountFor($customer);
            $account = ReceivableAccount::query()->lockForUpdate()->findOrFail($account->id);

            if ($currency !== $account->currency_code) {
                throw new BusinessRuleViolation(
                    "The customer account is in {$account->currency_code}; entries in another currency are not accepted.",
                    'LEDGER_CURRENCY_MISMATCH',
                );
            }
            $duplicate = ReceivableEntry::query()
                ->where('organization_id', $account->organization_id)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('entry_type', $type)
                ->exists();
            if ($duplicate) {
                throw new BusinessRuleViolation('This source document has already been posted.', 'LEDGER_DUPLICATE_SOURCE', status: 409);
            }

            $entry = new ReceivableEntry([
                'organization_id' => $account->organization_id,
                'branch_id' => $meta['branch_id'] ?? null,
                'receivable_account_id' => $account->id,
                'customer_id' => $customer->id,
                'entry_type' => $type,
                'direction' => $direction,
                'amount' => (string) BigDecimal::of($amount)->toScale(4),
                'currency_code' => $currency,
                'entry_date' => $entryDate->toDateString(),
                'posting_date' => $meta['posting_date'] ?? $entryDate->toDateString(),
                'due_date' => $meta['due_date'] ?? null,
                'number' => $meta['number'] ?? null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'sales_representative_id' => $meta['sales_representative_id'] ?? null,
                'reverses_entry_id' => $reverses?->id,
                'description' => $meta['description'] ?? null,
                'posted_by' => $actor === null ? null : (int) $actor->getAuthIdentifier(),
            ]);
            $entry->save();

            $this->audit->record('receivable_ledger.posted', 'accounts_receivable', $customer, [], [
                'entry_type' => $type->value,
                'direction' => $direction->value,
                'amount' => $entry->amount,
                'currency' => $currency,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reverses' => $reverses?->ulid,
            ], ['entry' => $entry->ulid], $actor === null ? null : (int) $actor->getAuthIdentifier());

            $this->journal->record($entry);

            return $entry;
        });
    }
}
