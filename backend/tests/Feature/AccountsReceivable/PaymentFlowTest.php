<?php

namespace Tests\Feature\AccountsReceivable;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class PaymentFlowTest extends ArTestCase
{
    #[Test]
    public function partial_payments_allocate_across_invoices_and_the_balances_reconcile(): void
    {
        $customer = $this->customer();
        $a = $this->postedFor($customer, '4', '100.00'); // 400
        $b = $this->postedFor($customer, '3', '100.00'); // 300
        $c = $this->postedFor($customer, '2', '100.00'); // 200
        $this->assertSame('900.0000', $this->balance($customer));

        // 600 pays A fully (400) and part of B (200); C untouched.
        $maker = $this->arUser();
        $id = $this->payment($maker, $customer, '600.00', 'cash', ['allocations' => [['invoice_id' => $a['invoice'], 'amount' => '400.00'], ['invoice_id' => $b['invoice'], 'amount' => '200.00']]]);
        // Planned allocations reserve but do not settle, and unverified cash is not money.
        $this->assertSame('900.0000', $this->balance($customer));
        $this->assertSame('400.0000', $this->outstandingOf($a['invoice']));
        $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
        $this->actingAs($this->arUser())->postJson(self::AR."/payments/{$id}/verify")->assertOk()->assertJsonPath('data.status', 'verified')->assertJsonPath('data.unallocated_amount', '0.0000');

        $this->assertSame('300.0000', $this->balance($customer));
        $this->assertSame('0.0000', $this->outstandingOf($a['invoice']));
        $this->assertSame('100.0000', $this->outstandingOf($b['invoice']));
        $this->assertSame('200.0000', $this->outstandingOf($c['invoice']));

        // Cannot allocate more than the invoice owes, nor from an exhausted payment.
        $second = $this->verifiedCash($customer, '500.00');
        $user = $this->arUser();
        $this->actingAs($user)->postJson(self::AR."/payments/{$second}/allocations", ['allocations' => [['invoice_id' => $b['invoice'], 'amount' => '100.01']]])->assertStatus(409)->assertJsonPath('code', 'ALLOCATION_EXCEEDS_INVOICE');
        $this->actingAs($user)->postJson(self::AR."/payments/{$second}/allocations", ['allocations' => [['invoice_id' => $b['invoice'], 'amount' => '100.00'], ['invoice_id' => $c['invoice'], 'amount' => '200.00']]])->assertOk()->assertJsonPath('data.unallocated_amount', '200.0000');
        $this->assertSame('0.0000', $this->outstandingOf($b['invoice']));
        $this->actingAs($user)->postJson(self::AR."/payments/{$second}/allocations", ['allocations' => [['invoice_id' => $c['invoice'], 'amount' => '0.01']]])->assertStatus(409);

        // 200 is an advance: the ledger is negative (customer credit), invoices are all settled.
        $this->assertSame('-200.0000', $this->balance($customer));
        $this->assertSame(0, DB::table('customer_invoice_receivables')->whereRaw('total - settled_amount > 0')->count());
        $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}")->assertOk()->assertJsonPath('data.unallocated_credit', '200.0000')->assertJsonPath('data.outstanding_balance', '-200.0000');
    }

    #[Test]
    public function an_advance_is_allocated_to_a_later_invoice_and_allocation_can_be_reversed(): void
    {
        $customer = $this->customer();
        $advance = $this->verifiedCash($customer, '700.00');
        $this->assertSame('-700.0000', $this->balance($customer));

        $invoice = $this->postedFor($customer, '5', '100.00'); // 500
        $this->assertSame('-200.0000', $this->balance($customer));
        $user = $this->arUser();
        $eligible = $this->actingAs($user)->getJson(self::AR."/payments/{$advance}/eligible-invoices?strategy=oldest_due_first")->assertOk();
        $eligible->assertJsonPath('data.0.suggested', '500.0000');

        $this->actingAs($user)->postJson(self::AR."/payments/{$advance}/allocations", ['strategy' => 'oldest_due_first'])->assertOk()->assertJsonPath('data.unallocated_amount', '200.0000');
        $this->assertSame('0.0000', $this->outstandingOf($invoice['invoice']));

        $allocation = DB::table('customer_allocations')->where('status', 'applied')->value('ulid');
        $this->actingAs($user)->postJson(self::AR."/payments/{$advance}/allocations/{$allocation}/release", ['reason' => 'Wrong invoice'])->assertOk()->assertJsonPath('data.unallocated_amount', '700.0000');
        $this->assertSame('500.0000', $this->outstandingOf($invoice['invoice']));
        $this->assertSame('released', DB::table('customer_allocations')->value('status'));
        $this->actingAs($user)->postJson(self::AR."/payments/{$advance}/allocations/{$allocation}/release", ['reason' => 'Again'])->assertStatus(409);
    }

    #[Test]
    public function reversing_a_verified_payment_restores_the_receivable(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '5', '100.00');
        $id = $this->verifiedCash($customer, '500.00', [['invoice_id' => $ctx['invoice'], 'amount' => '500.00']]);
        $this->assertSame('0.0000', $this->balance($customer));

        $user = $this->arUser();
        $this->actingAs($user)->postJson(self::AR."/payments/{$id}/reverse", ['reason' => 'Bounced at bank'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('500.0000', $this->balance($customer));
        $this->assertSame('500.0000', $this->outstandingOf($ctx['invoice']));
        $this->assertSame(2, DB::table('customer_receivable_entries')->whereIn('entry_type', ['payment', 'reversal'])->count());
        $this->actingAs($user)->postJson(self::AR."/payments/{$id}/reverse", ['reason' => 'Twice'])->assertStatus(422);
    }

    #[Test]
    public function a_bank_transfer_is_money_only_after_verification_and_a_reference_cannot_repeat(): void
    {
        $customer = $this->customer();
        $this->postedFor($customer, '5', '100.00');
        $maker = $this->arUser();
        $extra = ['bank_name' => 'BOC', 'reference' => 'TRX-1001', 'transfer_date' => $this->today(), 'account_last4' => '12345678'];
        $id = $this->payment($maker, $customer, '500.00', 'bank_transfer', $extra);
        $this->actingAs($maker)->postJson(self::AR.'/payments', ['customer_id' => $customer->ulid, 'method' => 'bank_transfer', 'amount' => '10.00', 'collection_date' => $this->today()] + $extra)->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_TRANSFER_REFERENCE');
        $this->actingAs($maker)->getJson(self::AR."/payments/{$id}")->assertOk()->assertJsonPath('data.account_reference', '****5678');

        $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
        $this->assertSame('500.0000', $this->balance($customer), 'a submitted slip is not money');

        // Without the verify permission the transfer cannot be confirmed.
        $cashier = $this->arUser([AccountsReceivablePermissions::TRANSFERS_VERIFY]);
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/verify")->assertForbidden();
        $this->assertSame('500.0000', $this->balance($customer));
        $this->actingAs($this->arUser())->postJson(self::AR."/payments/{$id}/verify")->assertOk();
        $this->assertSame('0.0000', $this->balance($customer));

        // A rejected transfer frees its reference.
        $second = $this->payment($maker, $customer, '50.00', 'bank_transfer', ['reference' => 'TRX-2', 'bank_name' => 'BOC', 'transfer_date' => $this->today()]);
        $this->actingAs($maker)->postJson(self::AR."/payments/{$second}/submit")->assertOk();
        $this->actingAs($this->arUser())->postJson(self::AR."/payments/{$second}/reject", ['reason' => 'No credit on statement'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->payment($maker, $customer, '50.00', 'bank_transfer', ['reference' => 'TRX-2', 'bank_name' => 'BOC', 'transfer_date' => $this->today()]);
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'payment')->count());
    }

    #[Test]
    public function a_cheque_reduces_the_receivable_only_when_it_clears_and_a_dishonour_restores_it(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '5', '100.00');
        $maker = $this->arUser();
        $cheque = ['cheque_number' => '000123', 'bank_name' => 'Sampath', 'bank_branch' => 'Fort', 'cheque_date' => $this->today()];
        $id = $this->payment($maker, $customer, '500.00', 'cheque', ['cheque' => $cheque, 'allocations' => [['invoice_id' => $ctx['invoice'], 'amount' => '500.00']]]);
        $this->actingAs($maker)->postJson(self::AR.'/payments', ['customer_id' => $customer->ulid, 'method' => 'cheque', 'amount' => '500.00', 'collection_date' => $this->today(), 'cheque' => $cheque])->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_CHEQUE');
        $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
        $cashier = $this->arUser();
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/verify")->assertOk()->assertJsonPath('data.status', 'pending_clearance');
        $chequeId = $this->actingAs($cashier)->getJson(self::AR."/payments/{$id}")->json('data.cheque.id');

        // Received/pending cheque: still owed, cannot be cleared before it is deposited.
        $this->assertSame('500.0000', $this->balance($customer));
        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/clear", ['cleared_on' => $this->today()])->assertStatus(422);
        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/deposit", ['deposit_account' => 'Main A/C', 'deposit_reference' => 'DEP-1', 'deposited_on' => $this->today()])->assertOk()->assertJsonPath('data.status', 'deposited');
        $this->assertSame('500.0000', $this->balance($customer), 'a deposited cheque is not cleared money');
        $this->actingAs($cashier)->putJson(self::AR."/cheques/{$chequeId}", ['cheque_number' => '999'])->assertStatus(409)->assertJsonPath('code', 'CHEQUE_LOCKED');

        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/clear", ['cleared_on' => $this->today()])->assertOk()->assertJsonPath('data.status', 'cleared');
        $this->assertSame('0.0000', $this->balance($customer));
        $this->assertSame('0.0000', $this->outstandingOf($ctx['invoice']));
        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/clear", ['cleared_on' => $this->today()])->assertStatus(422);

        // Dishonour after clearance: receivable restored by reversal; records stay.
        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/dishonour", ['reason' => 'Refer to drawer', 'dishonoured_on' => $this->today()])->assertOk()->assertJsonPath('data.status', 'dishonoured');
        $this->assertSame('500.0000', $this->balance($customer));
        $this->assertSame('500.0000', $this->outstandingOf($ctx['invoice']));
        $this->assertSame('reversed', DB::table('customer_payments')->value('status'));
        $this->assertSame(1, DB::table('customer_cheques')->count());
        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/dishonour", ['reason' => 'Again', 'dishonoured_on' => $this->today()])->assertStatus(422);
    }

    #[Test]
    public function a_cheque_dishonoured_before_clearance_never_touches_the_ledger(): void
    {
        $customer = $this->customer();
        $this->postedFor($customer, '2', '100.00');
        $maker = $this->arUser();
        $id = $this->payment($maker, $customer, '200.00', 'cheque', ['cheque' => ['cheque_number' => '777', 'bank_name' => 'HNB', 'cheque_date' => $this->today()]]);
        $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
        $cashier = $this->arUser();
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/verify")->assertOk();
        $chequeId = $this->actingAs($cashier)->getJson(self::AR."/payments/{$id}")->json('data.cheque.id');
        $this->actingAs($cashier)->postJson(self::AR."/cheques/{$chequeId}/dishonour", ['reason' => 'Signature differs', 'dishonoured_on' => $this->today()])->assertOk();
        $this->assertSame('200.0000', $this->balance($customer));
        $this->assertSame(0, DB::table('customer_receivable_entries')->where('entry_type', 'payment')->count());
        $this->assertSame('rejected', DB::table('customer_payments')->value('status'));
    }

    #[Test]
    public function receipts_keep_their_number_and_reprints_create_no_payment(): void
    {
        $customer = $this->customer();
        $id = $this->verifiedCash($customer, '250.00');
        $user = $this->arUser();
        $first = $this->actingAs($user)->getJson(self::AR."/payments/{$id}/receipt")->assertOk();
        $number = $first->json('data.receipt_number');
        $this->assertStringStartsWith('RCT-', $number);
        $this->actingAs($user)->postJson(self::AR."/payments/{$id}/receipt/print")->assertOk()->assertJsonPath('data.reprint', false);
        $this->actingAs($user)->postJson(self::AR."/payments/{$id}/receipt/print")->assertOk()->assertJsonPath('data.reprint', true)->assertJsonPath('data.receipt_number', $number);
        $this->assertSame(1, DB::table('customer_payments')->count());
        $this->assertSame(1, DB::table('customer_receivable_entries')->count());

        $draft = $this->payment($user, $customer, '10.00');
        $this->actingAs($user)->getJson(self::AR."/payments/{$draft}/receipt")->assertStatus(409);
    }

    #[Test]
    public function money_is_exact_and_invalid_amounts_are_refused(): void
    {
        $customer = $this->customer();
        $user = $this->arUser();
        $this->actingAs($user)->postJson(self::AR.'/payments', ['customer_id' => $customer->ulid, 'method' => 'cash', 'amount' => '10.12345', 'collection_date' => $this->today()])->assertStatus(422);
        $this->actingAs($user)->postJson(self::AR.'/payments', ['customer_id' => $customer->ulid, 'method' => 'cash', 'amount' => '0.00', 'collection_date' => $this->today()])->assertStatus(422);
        $this->actingAs($user)->postJson(self::AR.'/payments', ['customer_id' => $customer->ulid, 'method' => 'cash', 'amount' => '10.00', 'collection_date' => now('Asia/Colombo')->addDay()->toDateString()])->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_DATE_IN_FUTURE');
        $id = $this->payment($user, $customer, '0.1000');
        $this->assertSame('0.1000', DB::table('customer_payments')->where('ulid', $id)->value('amount'));
    }
}
