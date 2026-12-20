<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Enums\LedgerEntryType;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use App\Modules\Suppliers\Services\SupplierBalances;
use App\Modules\Suppliers\Services\SupplierLedger;
use App\Modules\Suppliers\SupplierPermissions as P;
use Brick\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

class SupplierAccountTest extends SupplierTestCase
{
    private function ledger(): SupplierLedger
    {
        return app(SupplierLedger::class);
    }

    private function enable(LedgerEntryType ...$types): void
    {
        config(['erp.suppliers.ledger.enabled_entry_types' => array_map(fn (LedgerEntryType $t) => $t->value, $types)]);
    }

    private function account(string $supplierId): SupplierAccount
    {
        return SupplierAccount::query()->where('supplier_id', $this->model($supplierId)->id)->firstOrFail();
    }

    private function lkr(string $amount): Money
    {
        return Amounts::parse($amount, 'LKR');
    }

    private function balance(SupplierAccount $account): Money
    {
        return app(SupplierBalances::class)->balance($account);
    }

    #[Test]
    public function the_account_exists_only_after_approval(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}/account")->assertNotFound();

        $this->approved($admin, $id);
        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}/account")->assertOk()
            ->assertJsonPath('data.account_reference', 'SUP-00001')->assertJsonPath('data.currency_code', 'LKR')->assertJsonPath('data.status', 'pending');
        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}")->assertJsonPath('data.account.account_reference', 'SUP-00001');
    }

    #[Test]
    public function balances_are_reported_as_unavailable_not_as_zero_until_purchasing_can_post(): void
    {
        $this->enable(); // no entry type enabled: the Stage 2.2 baseline
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $this->actingAs($admin);

        $this->getJson("/api/v1/suppliers/{$id}/account/balance")->assertOk()
            ->assertJsonPath('data.available', false)->assertJsonPath('data.balance', null)->assertJsonPath('data.outstanding_payable', null)
            ->assertJsonPath('data.outstanding_invoices.available', false)
            ->assertJsonPath('data.credit_limit', ['amount' => '500000.0000', 'currency' => 'LKR']);
        $this->getJson("/api/v1/suppliers/{$id}/account/transactions")->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.available', false);
        $this->getJson("/api/v1/suppliers/{$id}/account/statement?from=2026-01-01&to=2026-12-31")->assertOk()
            ->assertJsonPath('data.available', false)->assertJsonPath('data.opening_balance', null)->assertJsonCount(0, 'data.lines');
    }

    #[Test]
    public function nothing_can_be_posted_unless_the_owning_stage_has_enabled_the_entry_type(): void
    {
        $this->enable(); // Purchasing enables entry types by default; start from none.
        $account = $this->account($this->active($this->supplierAdmin()));

        $this->expectException(BusinessRuleViolation::class);
        $this->expectExceptionMessage('cannot be posted yet');
        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('100'), 'purchase_invoice', 1, Carbon::today());
    }

    #[Test]
    public function there_is_no_http_endpoint_that_writes_balances_or_entries(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $this->actingAs($admin);

        foreach (['account/balance', 'account/transactions', 'account/statement'] as $path) {
            $this->postJson("/api/v1/suppliers/{$id}/{$path}", ['amount' => '100'])->assertStatus(405);
            $this->putJson("/api/v1/suppliers/{$id}/{$path}", ['amount' => '100'])->assertStatus(405);
        }
        // The account itself accepts notes only; balance, currency and status are ignored.
        $this->putJson("/api/v1/suppliers/{$id}/account", ['internal_notes' => 'Pays on the 25th', 'balance' => '999', 'currency_code' => 'USD', 'status' => 'open'])
            ->assertOk()->assertJsonPath('data.internal_notes', 'Pays on the 25th')->assertJsonPath('data.currency_code', 'LKR');
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_account.updated', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function posted_entries_give_balances_and_a_running_statement(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $account = $this->account($id);
        $this->enable(LedgerEntryType::PurchaseInvoice, LedgerEntryType::Payment, LedgerEntryType::CreditNote);

        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('1000.50'), 'purchase_invoice', 11, Carbon::parse('2026-12-01'), $admin, 'INV-1');
        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('500'), 'purchase_invoice', 12, Carbon::parse('2026-12-10'), $admin, 'INV-2');
        $this->ledger()->post($account, LedgerEntryType::Payment, $this->lkr('700.25'), 'supplier_payment', 21, Carbon::parse('2026-12-15'), $admin);
        $this->ledger()->post($account, LedgerEntryType::CreditNote, $this->lkr('100'), 'credit_note', 31, Carbon::parse('2026-12-20'), $admin);

        $this->actingAs($admin);
        $this->getJson("/api/v1/suppliers/{$id}/account/balance")->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.balance', ['amount' => '700.2500', 'currency' => 'LKR'])
            ->assertJsonPath('data.outstanding_payable', ['amount' => '700.2500', 'currency' => 'LKR']);

        $this->getJson("/api/v1/suppliers/{$id}/account/transactions")->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.entry_type', 'credit_note')->assertJsonPath('meta.available', true);
        $this->getJson("/api/v1/suppliers/{$id}/account/transactions?from=2026-12-10&to=2026-12-15")->assertJsonCount(2, 'data');

        $statement = $this->getJson("/api/v1/suppliers/{$id}/account/statement?from=2026-12-05&to=2026-12-31")->assertOk();
        $statement->assertJsonPath('data.opening_balance.amount', '1000.5000')
            ->assertJsonPath('data.closing_balance.amount', '700.2500')->assertJsonCount(3, 'data.lines');
        $this->assertSame(['1500.5000', '800.2500', '700.2500'], array_column(array_column($statement->json('data.lines'), 'running_balance'), 'amount'));

        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_ledger.posted', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function an_advance_payment_makes_the_balance_negative_and_the_outstanding_payable_zero(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $account = $this->account($id);
        $this->enable(LedgerEntryType::Payment);
        $this->ledger()->post($account, LedgerEntryType::Payment, $this->lkr('250'), 'supplier_payment', 1, Carbon::today());

        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}/account/balance")
            ->assertJsonPath('data.balance.amount', '-250.0000')->assertJsonPath('data.outstanding_payable.amount', '0.0000');
    }

    #[Test]
    public function a_source_document_posts_each_entry_type_once_and_must_be_named(): void
    {
        $account = $this->account($this->active($this->supplierAdmin()));
        $this->enable(LedgerEntryType::PurchaseInvoice);
        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('10'), 'purchase_invoice', 5, Carbon::today());

        try {
            $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('10'), 'purchase_invoice', 5, Carbon::today());
            $this->fail('Duplicate source must be refused.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('LEDGER_DUPLICATE_SOURCE', $e->errorCode);
        }
        foreach ([['', 5], ['purchase_invoice', 0]] as [$type, $sourceId]) {
            try {
                $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('10'), $type, $sourceId, Carbon::today());
                $this->fail('A source document is required.');
            } catch (BusinessRuleViolation $e) {
                $this->assertSame('LEDGER_SOURCE_REQUIRED', $e->errorCode);
            }
        }
        $this->assertSame(1, SupplierLedgerEntry::query()->count());

        // The database enforces the same rule independent of the service.
        $this->expectException(QueryException::class);
        DB::table('supplier_ledger_entries')->insert([
            'ulid' => (string) Str::ulid(), 'organization_id' => $account->organization_id, 'supplier_account_id' => $account->id,
            'entry_type' => 'purchase_invoice', 'direction' => 'credit', 'amount' => '10.0000', 'currency_code' => 'LKR',
            'entry_date' => '2026-12-01', 'source_type' => 'purchase_invoice', 'source_id' => 5, 'created_at' => now(),
        ]);
    }

    #[Test]
    public function amounts_must_be_positive_and_in_the_account_currency(): void
    {
        $account = $this->account($this->active($this->supplierAdmin()));
        $this->enable(LedgerEntryType::PurchaseInvoice);

        $cases = [[$this->lkr('0'), 'LEDGER_AMOUNT_INVALID'], [$this->lkr('-5'), 'LEDGER_AMOUNT_INVALID'], [Amounts::parse('10', 'USD'), 'LEDGER_CURRENCY_MISMATCH']];
        foreach ($cases as $n => [$amount, $code]) {
            try {
                $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $amount, 'purchase_invoice', 100 + $n, Carbon::today());
                $this->fail('Expected refusal.');
            } catch (BusinessRuleViolation $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertSame(0, SupplierLedgerEntry::query()->count());
    }

    #[Test]
    public function entries_are_immutable_and_corrected_by_one_reversal(): void
    {
        $admin = $this->supplierAdmin();
        $account = $this->account($this->active($admin));
        $this->enable(LedgerEntryType::PurchaseInvoice, LedgerEntryType::Reversal);
        $entry = $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('300'), 'purchase_invoice', 7, Carbon::today());

        try {
            $entry->description = 'edited';
            $entry->save();
            $this->fail('Entries must be immutable.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }
        try {
            $entry->delete();
            $this->fail('Entries must not be deletable.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $reversal = $this->ledger()->reverse($entry, 'purchase_invoice_cancellation', 7, Carbon::today(), $admin, 'Duplicate invoice');
        $this->assertSame('debit', $reversal->direction->value);
        $this->assertSame($entry->id, $reversal->reverses_entry_id);
        $this->assertTrue($this->balance($account)->isZero());

        try {
            $this->ledger()->reverse($entry, 'purchase_invoice_cancellation', 8, Carbon::today());
            $this->fail('An entry can be reversed once.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('LEDGER_ENTRY_ALREADY_REVERSED', $e->errorCode);
        }
        try {
            $this->ledger()->reverse($reversal, 'x', 9, Carbon::today());
            $this->fail('A reversal cannot be reversed.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('LEDGER_ENTRY_NOT_REVERSIBLE', $e->errorCode);
        }
    }

    #[Test]
    public function the_database_refuses_to_update_or_delete_entries(): void
    {
        $account = $this->account($this->active($this->supplierAdmin()));
        $this->enable(LedgerEntryType::PurchaseInvoice);
        $entry = $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('5'), 'purchase_invoice', 70, Carbon::today());

        $this->expectException(QueryException::class);
        DB::table('supplier_ledger_entries')->where('id', $entry->id)->update(['amount' => '9999.0000']);
    }

    #[Test]
    public function a_pending_account_takes_nothing_and_a_suspended_one_takes_no_new_payables(): void
    {
        $admin = $this->supplierAdmin();
        $this->enable(LedgerEntryType::PurchaseInvoice, LedgerEntryType::Payment);
        $id = $this->approved($admin, $this->register($admin));
        $account = $this->account($id);

        try {
            $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('1'), 'purchase_invoice', 1, Carbon::today());
            $this->fail('A pending account takes nothing.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('SUPPLIER_ACCOUNT_NOT_OPEN', $e->errorCode);
        }

        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk();
        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('100'), 'purchase_invoice', 2, Carbon::today());
        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Paused'])->assertOk();

        try {
            $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('1'), 'purchase_invoice', 3, Carbon::today());
            $this->fail('A suspended account takes no new invoices.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('SUPPLIER_ACCOUNT_SUSPENDED', $e->errorCode);
        }
        // Settling what is already owed still works, and the history is intact.
        $this->ledger()->post($account, LedgerEntryType::Payment, $this->lkr('100'), 'supplier_payment', 4, Carbon::today());
        $this->assertTrue($this->balance($account)->isZero());
        $this->assertSame(2, SupplierLedgerEntry::query()->count());
    }

    #[Test]
    public function the_account_currency_is_locked_once_it_has_transactions(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $account = $this->account($id);
        $this->enable(LedgerEntryType::PurchaseInvoice);
        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('100'), 'purchase_invoice', 1, Carbon::today());

        $this->actingAs($admin)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['currency_code' => 'USD', 'reason' => 'Switching currency']))
            ->assertStatus(422)->assertJsonPath('code', 'SUPPLIER_ACCOUNT_CURRENCY_LOCKED');
        $this->assertSame(1, $this->model($id)->terms()->count());
    }

    #[Test]
    public function financial_information_needs_its_own_permissions(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $account = $this->account($id);
        $this->enable(LedgerEntryType::PurchaseInvoice);
        $this->ledger()->post($account, LedgerEntryType::PurchaseInvoice, $this->lkr('100'), 'purchase_invoice', 1, Carbon::today());

        $viewer = $this->userWithPermissions([P::VIEW]);
        foreach (['account', 'account/balance', 'account/transactions', 'account/statement?from=2026-01-01&to=2026-12-31'] as $path) {
            $this->actingAs($viewer)->getJson("/api/v1/suppliers/{$id}/{$path}")->assertForbidden();
        }
        $this->actingAs($viewer)->getJson("/api/v1/suppliers/{$id}")->assertJsonMissingPath('data.account');

        $accounts = $this->userWithPermissions([P::VIEW, P::VIEW_ACCOUNTS]);
        $this->actingAs($accounts)->getJson("/api/v1/suppliers/{$id}/account")->assertOk();
        $this->actingAs($accounts)->getJson("/api/v1/suppliers/{$id}/account/balance")->assertForbidden();

        $balances = $this->userWithPermissions([P::VIEW, P::VIEW_ACCOUNTS, P::VIEW_BALANCES]);
        $this->actingAs($balances)->getJson("/api/v1/suppliers/{$id}/account/balance")->assertOk()
            ->assertJsonPath('data.balance.amount', '100.0000')->assertJsonPath('data.credit_limit', null);
        $this->actingAs($balances)->getJson("/api/v1/suppliers/{$id}/account/transactions")->assertForbidden();
        $this->actingAs($balances)->putJson("/api/v1/suppliers/{$id}/account", ['internal_notes' => 'x'])->assertForbidden();

        $transactions = $this->userWithPermissions([P::VIEW, P::VIEW_TRANSACTIONS]);
        $this->actingAs($transactions)->getJson("/api/v1/suppliers/{$id}/account/transactions")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($transactions)->getJson("/api/v1/suppliers/{$id}/account/statement?from=2026-01-01&to=2026-12-31")->assertForbidden();

        $foreign = $this->foreignSupplier($this->otherOrganization());
        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$foreign->ulid}/account")->assertNotFound();
    }
}
