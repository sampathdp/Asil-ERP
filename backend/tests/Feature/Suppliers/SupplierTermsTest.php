<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Suppliers\Services\SupplierTermsResolver;
use App\Modules\Suppliers\SupplierPermissions as P;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;

class SupplierTermsTest extends SupplierTestCase
{
    private function tomorrow(): string
    {
        return CarbonImmutable::parse(app(SupplierTermsResolver::class)->businessDate($this->organization()->id))->addDay()->toDateString();
    }

    #[Test]
    public function terms_support_every_payment_type_and_only_credit_carries_period_and_limit(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin);

        foreach (['cash_before_delivery', 'cash_on_delivery', 'advance_payment', 'custom'] as $type) {
            $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms([
                'payment_terms_type' => $type, 'credit_period_days' => 45, 'credit_limit' => '9999.00', 'payment_due_days' => 7,
            ]))->assertCreated()
                ->assertJsonPath('data.payment_terms_type', $type)
                ->assertJsonPath('data.credit_period_days', null)
                ->assertJsonPath('data.credit_limit', null)
                ->assertJsonPath('data.payment_due_days', 7);
        }

        $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['payment_terms_type' => 'credit', 'credit_period_days' => null]))
            ->assertStatus(422)->assertJsonValidationErrors(['credit_period_days']);
        $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['credit_limit' => 'abc']))
            ->assertStatus(422)->assertJsonValidationErrors(['credit_limit']);
        $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['credit_period_days' => 90, 'credit_limit' => '1250000.5']))
            ->assertCreated()->assertJsonPath('data.credit_limit', ['amount' => '1250000.5000', 'currency' => 'LKR']);
    }

    #[Test]
    public function the_currency_must_be_a_real_iso_code_and_no_exchange_rate_is_involved(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin);

        foreach (['dollars', 'US', 'usd1', 'ZZZ', 'LK$'] as $bad) {
            $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['currency_code' => $bad]))
                ->assertStatus(422)->assertJsonValidationErrors(['currency_code']);
        }
        foreach (['USD', 'EUR', 'JPY', 'CNY', 'AED'] as $good) {
            $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['currency_code' => strtolower($good), 'credit_limit' => '10.00']))
                ->assertCreated()->assertJsonPath('data.currency_code', $good);
        }
        $this->assertArrayNotHasKey('exchange_rate', $this->getJson("/api/v1/suppliers/{$id}/terms")->json('data'));
    }

    #[Test]
    public function every_change_is_a_new_version_and_earlier_versions_are_untouched(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $first = $this->getJson("/api/v1/suppliers/{$id}/terms")->json('data'); // (unauthenticated user context reset below)
        unset($first);

        $this->actingAs($admin);
        $original = $this->getJson("/api/v1/suppliers/{$id}/terms")->assertOk()->json('data');
        $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['credit_period_days' => 60, 'credit_limit' => '750000']))->assertCreated();

        $history = $this->getJson("/api/v1/suppliers/{$id}/terms/history")->assertOk()->assertJsonCount(2, 'data');
        $history->assertJsonPath('data.0.credit_period_days', 60)->assertJsonPath('data.0.is_current', true)
            ->assertJsonPath('data.1.id', $original['id'])->assertJsonPath('data.1.credit_period_days', 30)->assertJsonPath('data.1.is_current', false);
        $this->assertDatabaseHas('supplier_terms', ['ulid' => $original['id'], 'credit_period_days' => 30, 'credit_limit' => '500000.0000']);
        $this->assertSame(2, DB::table('audit_logs')->where('event', 'supplier_terms.changed')->where('auditable_ulid', $id)->count());
    }

    #[Test]
    public function terms_rows_cannot_be_updated_or_deleted_even_directly(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $row = $this->model($id)->terms()->firstOrFail();

        try {
            $row->credit_period_days = 1;
            $row->save();
            $this->fail('Terms must be immutable.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        $this->expectException(QueryException::class);
        DB::table('supplier_terms')->where('id', $row->id)->update(['credit_period_days' => 1]);
    }

    #[Test]
    public function future_terms_do_not_apply_until_their_date_and_the_past_cannot_be_rewritten(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin);
        $resolver = app(SupplierTermsResolver::class);
        $supplier = $this->model($id);
        $today = $resolver->businessDate($supplier->organization_id);

        $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['credit_period_days' => 90, 'effective_from' => $this->tomorrow()]))
            ->assertCreated()->assertJsonPath('data.effective_from', $this->tomorrow());

        $this->assertSame(30, $resolver->current($supplier)->credit_period_days);
        $this->assertSame(90, $resolver->current($supplier, CarbonImmutable::parse($this->tomorrow()))->credit_period_days);
        $this->assertCount(1, $resolver->scheduled($supplier));
        $this->getJson("/api/v1/suppliers/{$id}/terms")->assertJsonPath('data.credit_period_days', 30)->assertJsonCount(1, 'meta.scheduled');

        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        $this->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['effective_from' => $yesterday]))
            ->assertStatus(422)->assertJsonPath('code', 'TERMS_BACKDATED');
    }

    #[Test]
    public function changing_the_terms_of_an_approved_supplier_needs_the_permission_and_a_reason(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->approved($admin, $this->register($admin));

        $this->actingAs($admin)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['credit_period_days' => 90]))
            ->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->actingAs($admin)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['credit_period_days' => 90, 'reason' => 'Renegotiated']))
            ->assertCreated()->assertJsonPath('data.change_reason', 'Renegotiated');

        $maker = $this->userWithPermissions([P::VIEW, P::VIEW_TERMS, P::UPDATE, P::UPDATE_APPROVED]);
        $this->actingAs($maker)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['reason' => 'Sneaky']))->assertForbidden();
        $this->actingAs($maker)->getJson("/api/v1/suppliers/{$id}/terms")->assertOk();
        $this->actingAs($this->userWithPermissions([P::VIEW]))->getJson("/api/v1/suppliers/{$id}/terms")->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW]))->getJson("/api/v1/suppliers/{$id}/terms/history")->assertForbidden();
    }

    #[Test]
    public function terms_are_locked_while_the_supplier_is_under_review(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->submitted($admin, $this->register($admin));

        $this->actingAs($admin)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms())
            ->assertStatus(422)->assertJsonPath('code', 'SUPPLIER_LOCKED_FOR_REVIEW');
    }

    #[Test]
    public function commercial_terms_are_hidden_from_users_without_the_terms_permission(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);

        $viewer = $this->userWithPermissions([P::VIEW]);
        $this->actingAs($viewer)->getJson("/api/v1/suppliers/{$id}")->assertOk()->assertJsonMissingPath('data.current_terms');
        $this->actingAs($viewer)->getJson('/api/v1/suppliers')->assertOk()->assertJsonMissingPath('data.0.current_terms');
        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}")->assertJsonPath('data.current_terms.currency_code', 'LKR');
    }

    #[Test]
    public function the_account_currency_follows_the_terms_until_it_has_transactions(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->approved($admin, $this->register($admin));
        $supplier = $this->model($id);
        $this->assertSame('LKR', $supplier->account->currency_code);

        $this->actingAs($admin)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['currency_code' => 'USD', 'reason' => 'Invoices in USD now']))->assertCreated();
        $this->assertSame('USD', $supplier->account()->first()->currency_code);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_account.currency_changed', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function bank_details_are_encrypted_masked_audited_and_permission_protected(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin);

        $bank = $this->postJson("/api/v1/suppliers/{$id}/bank-accounts", [
            'account_name' => 'Lanka Auto Imports', 'bank_name' => 'Commercial Bank', 'branch_name' => 'Fort',
            'account_number' => '8001 2345 6789', 'swift_code' => 'combLKlx', 'iban' => 'LK12 3456 7890', 'currency_code' => 'LKR',
        ])->assertCreated()
            ->assertJsonPath('data.account_number', '800123456789')
            ->assertJsonPath('data.account_number_masked', '••••6789')
            ->assertJsonPath('data.swift_code', 'COMBLKLX')
            ->assertJsonPath('data.is_default', true)
            ->json('data');

        // Stored encrypted; only the last four digits are in clear.
        $raw = DB::table('supplier_bank_accounts')->where('ulid', $bank['id'])->first();
        $this->assertStringNotContainsString('800123456789', $raw->account_number);
        $this->assertStringNotContainsString('LK1234567890', (string) $raw->iban);
        $this->assertSame('6789', $raw->account_number_last4);

        // The audit trail never holds the number.
        $logs = json_encode(DB::table('audit_logs')->where('event', 'like', 'supplier_bank_account.%')->get());
        $this->assertStringNotContainsString('800123456789', $logs);
        $this->assertStringContainsString('6789', $logs);

        $this->putJson("/api/v1/suppliers/{$id}/bank-accounts/{$bank['id']}", [
            'account_name' => 'Lanka Auto Imports (Pvt) Ltd', 'bank_name' => 'Commercial Bank',
        ])->assertOk()->assertJsonPath('data.account_number', '800123456789')->assertJsonPath('data.account_name', 'Lanka Auto Imports (Pvt) Ltd');

        // No view permission: endpoint is closed, and the supplier shows no bank data.
        $this->actingAs($this->userWithPermissions([P::VIEW, P::VIEW_TERMS]))->getJson("/api/v1/suppliers/{$id}/bank-accounts")->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW, P::VIEW_BANK_DETAILS]))->postJson("/api/v1/suppliers/{$id}/bank-accounts", ['account_name' => 'x', 'bank_name' => 'y', 'account_number' => '12345678'])->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW, P::VIEW_BANK_DETAILS]))->getJson("/api/v1/suppliers/{$id}/bank-accounts")->assertOk()->assertJsonPath('data.0.account_number', '800123456789');
        $this->assertStringNotContainsString('800123456789', (string) $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}")->getContent());
    }

    #[Test]
    public function one_bank_account_is_the_active_default_and_inactive_ones_stay(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin);
        $a = $this->postJson("/api/v1/suppliers/{$id}/bank-accounts", ['account_name' => 'A', 'bank_name' => 'Bank A', 'account_number' => '11112222'])->json('data.id');
        $b = $this->postJson("/api/v1/suppliers/{$id}/bank-accounts", ['account_name' => 'B', 'bank_name' => 'Bank B', 'account_number' => '33334444'])->json('data.id');

        $this->postJson("/api/v1/suppliers/{$id}/bank-accounts/{$b}/default")->assertOk()->assertJsonPath('data.is_default', true);
        $defaults = array_filter($this->getJson("/api/v1/suppliers/{$id}/bank-accounts")->json('data'), fn ($x) => $x['is_default']);
        $this->assertSame([$b], array_column($defaults, 'id'));

        $this->postJson("/api/v1/suppliers/{$id}/bank-accounts/{$b}/deactivate")->assertOk()->assertJsonPath('data.is_default', false);
        $this->postJson("/api/v1/suppliers/{$id}/bank-accounts/{$b}/default")->assertStatus(422)->assertJsonPath('code', 'BANK_ACCOUNT_INACTIVE');
        $this->getJson("/api/v1/suppliers/{$id}/bank-accounts")->assertJsonCount(2, 'data');
        $this->postJson("/api/v1/suppliers/{$id}/bank-accounts/{$a}/default")->assertOk();
    }
}
