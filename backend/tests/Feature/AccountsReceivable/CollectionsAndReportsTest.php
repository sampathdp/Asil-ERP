<?php

namespace Tests\Feature\AccountsReceivable;

use App\Modules\AccountsReceivable\AccountsReceivablePermissions as AP;
use App\Modules\AccountsReceivable\Services\CustomerReceivablesService;
use App\Modules\AccountsReceivable\Services\ReceivableReports;
use App\Modules\Shared\Contracts\CustomerReceivables;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class CollectionsAndReportsTest extends ArTestCase
{
    #[Test]
    public function a_representative_collection_is_verified_by_someone_else_and_differences_become_discrepancies(): void
    {
        $repUser = $this->arUser([AP::VIEW_ALL]);
        $rep = $this->rep($repUser);
        $customer = $this->customer($rep);
        $ctx = $this->postedFor($customer, '5', '100.00');

        $id = $this->payment($repUser, $customer, '500.00', 'cash', ['allocations' => [['invoice_id' => $ctx['invoice'], 'amount' => '500.00']]]);
        $this->actingAs($repUser)->getJson(self::AR."/payments/{$id}")->assertOk()->assertJsonPath('data.representative', $rep->name);
        $this->actingAs($repUser)->postJson(self::AR."/payments/{$id}/submit")->assertOk();

        // The representative cannot confirm their own collection.
        $this->actingAs($repUser)->postJson(self::AR."/payments/{$id}/verify")->assertStatus(403)->assertJsonPath('code', 'SELF_VERIFICATION');

        // The cashier counted 450 against 500 reported, with 500 already reserved on the invoice.
        $cashier = $this->arUser();
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/verify", ['received_amount' => '450.00'])->assertStatus(409)->assertJsonPath('code', 'AMOUNT_BELOW_ALLOCATED');
        $alloc = DB::table('customer_allocations')->value('ulid');
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/allocations/{$alloc}/release", ['reason' => 'Short collection'])->assertOk();
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/allocations", ['allocations' => [['invoice_id' => $ctx['invoice'], 'amount' => '450.00']]])->assertOk();
        $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/verify", ['received_amount' => '450.00'])->assertOk()->assertJsonPath('data.amount', '450.0000')->assertJsonPath('data.reported_amount', '500.0000');

        $this->assertSame('50.0000', $this->balance($customer), 'only what was physically received reduces the receivable');
        $discrepancy = $this->actingAs($cashier)->getJson(self::AR.'/discrepancies?status=open')->assertOk()->assertJsonPath('data.0.difference', '-50.0000')->json('data.0.id');
        $this->actingAs($this->arUser([AP::COLLECTIONS_APPROVE_DISCREPANCY]))->postJson(self::AR."/discrepancies/{$discrepancy}/resolve", ['reason' => 'Rep to repay 50'])->assertForbidden();
        $this->actingAs($cashier)->postJson(self::AR."/discrepancies/{$discrepancy}/resolve", ['reason' => 'Rep repaid 50 in cash'])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->actingAs($cashier)->postJson(self::AR."/discrepancies/{$discrepancy}/resolve", ['reason' => 'Again'])->assertStatus(409);

        $report = $this->actingAs($cashier)->getJson(self::AR.'/reports/collection-performance')->assertOk();
        $this->assertSame($rep->name, $report->json('data.rows.0.representative'));
        $this->assertSame('500.0000', $report->json('data.rows.0.reported'));
        $this->assertSame('450.0000', $report->json('data.rows.0.collected'));
        $this->actingAs($cashier)->getJson(self::AR.'/reports/collection-discrepancies')->assertOk()->assertJsonPath('data.rows.0.status', 'resolved');
    }

    #[Test]
    public function representatives_see_only_their_own_customers_and_other_organisations_see_nothing(): void
    {
        $repUser = $this->arUser([AP::VIEW_ALL]);
        $rep = $this->rep($repUser);
        $mine = $this->customer($rep);
        $theirs = $this->customer($this->rep());
        $mineCtx = $this->postedFor($mine, '1', '100.00');
        $this->postedFor($theirs, '2', '100.00');
        $myPayment = $this->payment($repUser, $mine, '10.00');
        $otherPayment = $this->payment($this->arUser(), $theirs, '20.00');

        $list = $this->actingAs($repUser)->getJson(self::AR.'/customers')->assertOk();
        $this->assertSame([$mine->ulid], array_column($list->json('data'), 'customer_id'));
        $this->actingAs($repUser)->getJson(self::AR."/customers/{$theirs->ulid}")->assertNotFound();
        $this->actingAs($repUser)->getJson(self::AR."/customers/{$theirs->ulid}/statement")->assertNotFound();
        $this->actingAs($repUser)->getJson(self::AR."/payments/{$otherPayment}")->assertNotFound();
        $this->actingAs($repUser)->getJson(self::AR."/payments/{$myPayment}")->assertOk();
        $this->actingAs($repUser)->postJson(self::AR.'/payments', ['customer_id' => $theirs->ulid, 'method' => 'cash', 'amount' => '5.00', 'collection_date' => $this->today()])->assertStatus(422);
        $this->assertSame([$myPayment], array_column($this->actingAs($repUser)->getJson(self::AR.'/payments')->json('data'), 'id'));
        $this->actingAs($repUser)->getJson(self::AR.'/reports/outstanding-invoices')->assertOk()->assertJsonCount(1, 'data.rows');
        $this->actingAs($repUser)->getJson(self::AR.'/dashboard')->assertOk()->assertJsonPath('data.total_receivables', '100.0000');

        // Another organisation: nothing is visible or postable.
        $foreign = $this->foreignUser();
        $this->actingAs($foreign)->getJson(self::AR."/customers/{$mine->ulid}")->assertNotFound();
        $this->actingAs($foreign)->getJson(self::AR."/payments/{$myPayment}")->assertNotFound();
        $this->actingAs($foreign)->postJson(self::AR."/invoices/{$mineCtx['invoice']}/post")->assertNotFound();
        $this->actingAs($foreign)->getJson(self::AR.'/reports/outstanding-invoices')->assertOk()->assertJsonCount(0, 'data.rows');

        // Permission enforcement is on the server.
        $this->actingAs($this->userWithPermissions([]))->getJson(self::AR.'/customers')->assertForbidden();
        $this->actingAs($this->userWithPermissions([AP::VIEW]))->getJson(self::AR."/customers/{$mine->ulid}/transactions")->assertForbidden();
        $this->actingAs($this->userWithPermissions([AP::VIEW]))->getJson(self::AR.'/reports/ageing')->assertForbidden();
    }

    #[Test]
    public function adjustments_need_a_second_person_and_post_one_ledger_entry(): void
    {
        $customer = $this->customer();
        $maker = $this->arUser();
        $payload = ['customer_id' => $customer->ulid, 'adjustment_type' => 'opening_balance', 'amount' => '1500.00', 'adjustment_date' => $this->today(), 'reason' => 'Balance brought forward'];
        $id = $this->actingAs($maker)->postJson(self::AR.'/adjustments', $payload)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->assertSame('0.0000', $this->balance($customer), 'a requested adjustment changes nothing');
        $this->actingAs($maker)->postJson(self::AR."/adjustments/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');

        $approver = $this->arUser();
        $this->actingAs($approver)->postJson(self::AR."/adjustments/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame('1500.0000', $this->balance($customer));
        $this->actingAs($approver)->postJson(self::AR."/adjustments/{$id}/approve")->assertStatus(409);
        $this->actingAs($maker)->postJson(self::AR.'/adjustments', $payload)->assertStatus(409)->assertJsonPath('code', 'OPENING_BALANCE_EXISTS');

        $credit = $this->actingAs($maker)->postJson(self::AR.'/adjustments', ['adjustment_type' => 'credit', 'amount' => '500.00', 'reason' => 'Goodwill'] + $payload)->assertCreated()->json('data.id');
        $this->actingAs($approver)->postJson(self::AR."/adjustments/{$credit}/reject", ['reason' => 'Not agreed'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('1500.0000', $this->balance($customer));
        $this->actingAs($this->userWithPermissions([AP::ADJUSTMENTS_CREATE]))->postJson(self::AR."/adjustments/{$credit}/approve")->assertForbidden();
    }

    #[Test]
    public function statements_ageing_and_the_ledger_reconcile_with_unapplied_credits_shown_separately(): void
    {
        $customer = $this->customer();
        $this->postedFor($customer, '4', '100.00'); // 400
        $this->postedFor($customer, '6', '100.00'); // 600
        $this->verifiedCash($customer, '250.00'); // unallocated advance
        $user = $this->arUser();
        $today = $this->today();

        // Statement: opening 0, debits 1000, credits 250, closing = ledger balance.
        $statement = $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}/statement?date_from={$today}&date_to={$today}")->assertOk();
        $statement->assertJsonPath('data.opening_balance', '0.0000')->assertJsonPath('data.total_debits', '1000.0000')->assertJsonPath('data.total_credits', '250.0000')->assertJsonPath('data.closing_balance', '750.0000');
        $this->assertSame($this->balance($customer), $statement->json('data.closing_balance'));
        $this->assertCount(3, $statement->json('data.lines'));
        $this->assertSame('750.0000', $statement->json('data.lines.2.balance'));
        $this->assertCount(2, $statement->json('data.outstanding_invoices'));
        $this->assertNotEmpty($statement->json('data.company.name'));

        // A statement for a later period starts from the carried balance.
        $later = now('Asia/Colombo')->addDays(5)->toDateString();
        $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}/statement?date_from={$later}&date_to={$later}")->assertOk()->assertJsonPath('data.opening_balance', '750.0000')->assertJsonPath('data.closing_balance', '750.0000');
        $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}/statement?date_from={$later}&date_to={$today}")->assertStatus(422);

        // Ageing now: everything current; the 250 advance is "other balance", never assigned to an invoice.
        $ageing = $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}/ageing")->assertOk();
        $ageing->assertJsonPath('data.totals.total_outstanding', '1000.0000')->assertJsonPath('data.totals.current', '1000.0000')->assertJsonPath('data.totals.other_balance', '-250.0000')->assertJsonPath('data.totals.ledger_balance', '750.0000');

        // 45 days after the due date... invoices fall due in 30 days: as of +45 they are 15 days overdue, as of +100 they are 70.
        $d45 = now('Asia/Colombo')->addDays(45)->toDateString();
        $d100 = now('Asia/Colombo')->addDays(100)->toDateString();
        $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}/ageing?as_of={$d45}")->assertJsonPath('data.totals.d1_30', '1000.0000')->assertJsonPath('data.totals.current', '0.0000');
        $this->actingAs($user)->getJson(self::AR."/customers/{$customer->ulid}/ageing?as_of={$d100}")->assertJsonPath('data.totals.d61_90', '1000.0000');

        // Buckets add up to the total; an as-of date before the invoices shows nothing.
        $total = $this->actingAs($user)->getJson(self::AR.'/reports/ageing')->json('data.totals');
        $this->assertSame($total['total_outstanding'], number_format((float) $total['current'] + (float) $total['d1_30'] + (float) $total['d31_60'] + (float) $total['d61_90'] + (float) $total['d90_plus'], 4, '.', ''));
        $yesterday = now('Asia/Colombo')->subDay()->toDateString();
        $this->actingAs($user)->getJson(self::AR."/reports/ageing?as_of={$yesterday}")->assertOk()->assertJsonCount(0, 'data.rows');

        // Every named report runs and respects the same scope.
        foreach (app(ReceivableReports::class)->names() as $name) {
            $this->actingAs($user)->getJson(self::AR."/reports/{$name}?date_from={$today}&date_to={$today}")->assertOk()->assertJsonPath('data.name', $name);
        }
        $this->actingAs($user)->getJson(self::AR.'/reports/nope')->assertStatus(404);
        $dash = $this->actingAs($user)->getJson(self::AR.'/dashboard')->assertOk();
        $dash->assertJsonPath('data.total_receivables', '1000.0000')->assertJsonPath('data.unallocated_advances', '250.0000')->assertJsonPath('data.unpaid_invoices', 2);
        $this->assertSame('250.0000', $dash->json('data.todays_collections.amount'));

        // Account list: invoiced - collected = balance, available credit from the policy.
        $row = $this->actingAs($user)->getJson(self::AR.'/customers')->json('data.0');
        $this->assertSame('1000.0000', $row['total_invoiced']);
        $this->assertSame('250.0000', $row['total_collected']);
        $this->assertSame('750.0000', $row['outstanding_balance']);
        $this->assertSame('99250.0000', $row['available_credit']);
    }

    #[Test]
    public function credit_control_uses_real_receivables_and_an_unverified_cheque_does_not_count_as_money(): void
    {
        $customer = $this->customer(null, '1000.00');
        $ctx = $this->postedFor($customer, '9', '100.00'); // 900 owed of 1000
        $user = $this->arUser();

        // A cheque that is not cleared leaves the full 900 outstanding for credit control.
        $maker = $this->arUser();
        $id = $this->payment($maker, $customer, '900.00', 'cheque', ['cheque' => ['cheque_number' => '5', 'bank_name' => 'NTB', 'cheque_date' => $this->today()]]);
        $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
        $this->actingAs($user)->postJson(self::AR."/payments/{$id}/verify")->assertOk();
        $outstanding = app(CustomerReceivables::class)->outstanding($customer->organization_id, $customer->id);
        $this->assertSame('900.0000', (string) $outstanding->getAmount()->toScale(4));
        $this->assertInstanceOf(CustomerReceivablesService::class, app(CustomerReceivables::class));

        $warehouse = $ctx['warehouse'];
        $product = $this->pricedProduct('CC-1', '100.00');
        $this->stockIn($warehouse, $product, '50', '10.00');
        $payload = $this->orderPayload($customer, $warehouse, [[$product, '2']]);
        $maker2 = $this->salesUser();
        $this->actingAs($maker2)->postJson(self::ORDERS, $payload)->assertCreated();
        $order = $this->actingAs($maker2)->getJson(self::ORDERS)->json('data.0.id');
        // 900 owed + 200 more would exceed the 1000 limit: refused on the real receivable balance.
        $this->actingAs($maker2)->postJson(self::ORDERS."/{$order}/submit")->assertStatus(422)->assertJsonPath('code', 'CREDIT_LIMIT_EXCEEDED');
    }
}
