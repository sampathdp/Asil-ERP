<?php

namespace Tests\Feature\AccountsReceivable;

use App\Modules\AccountsReceivable\Enums\EntryType;
use App\Modules\AccountsReceivable\Models\ReceivableEntry;
use App\Modules\AccountsReceivable\Services\ReceivableLedger;
use App\Modules\Shared\Contracts\CustomerReceivables;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class ReceivablePostingTest extends ArTestCase
{
    #[Test]
    public function an_issued_invoice_posts_once_and_creates_the_receivable(): void
    {
        $customer = $this->customer();
        $ctx = $this->issuedFor($customer, '10', '100.00');
        $user = $this->arUser();

        $this->actingAs($user)->getJson(self::AR.'/pending-invoices')->assertOk()->assertJsonPath('data.0.total', '1000.0000');
        $this->actingAs($user)->postJson(self::AR."/invoices/{$ctx['invoice']}/post")->assertCreated()->assertJsonPath('data.total', '1000.0000');

        $this->assertSame('1000.0000', $this->balance($customer));
        $this->assertSame('posted', DB::table('sales_invoices')->where('ulid', $ctx['invoice'])->value('financial_posting_status'));
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'sales_invoice')->count());
        $row = DB::table('customer_invoice_receivables')->first();
        $this->assertSame('1000.0000', $row->total);
        $this->assertSame('0.0000', $row->settled_amount);
        $this->assertSame(now('Asia/Colombo')->addDays(30)->toDateString(), (string) $row->due_date);

        // Posting again is refused; nothing is duplicated.
        $this->actingAs($user)->postJson(self::AR."/invoices/{$ctx['invoice']}/post")->assertStatus(409)->assertJsonPath('code', 'INVOICE_ALREADY_POSTED');
        $this->assertSame(1, DB::table('customer_receivable_entries')->count());
        $this->assertSame('1000.0000', $this->balance($customer));

        // The sales credit check now sees real receivables through the contract.
        $outstanding = app(CustomerReceivables::class)->outstanding($customer->organization_id, $customer->id);
        $this->assertSame('1000.0000', (string) $outstanding->getAmount()->toScale(4));
    }

    #[Test]
    public function draft_and_cancelled_invoices_create_no_receivable(): void
    {
        $customer = $this->customer();
        $ctx = $this->issuedFor($customer, '2', '100.00');
        $user = $this->arUser();
        $this->actingAs($ctx['user'])->postJson("/api/v1/sales/invoices/{$ctx['invoice']}/cancel", ['reason' => 'Wrong customer'])->assertOk();

        $this->actingAs($user)->postJson(self::AR."/invoices/{$ctx['invoice']}/post")->assertStatus(409)->assertJsonPath('code', 'INVOICE_NOT_ISSUED');
        $this->assertSame(0, DB::table('customer_receivable_entries')->count());
    }

    #[Test]
    public function a_posted_invoice_cannot_be_cancelled_in_sales_until_its_posting_is_reversed(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '2', '100.00');
        $this->actingAs($ctx['user'])->postJson("/api/v1/sales/invoices/{$ctx['invoice']}/cancel", ['reason' => 'Mistake'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_POSTED');

        $this->actingAs($this->arUser())->postJson(self::AR."/invoices/{$ctx['invoice']}/reverse", ['reason' => 'Posted in error'])->assertOk();
        $this->assertSame('0.0000', $this->balance($customer));
        $this->assertSame(2, DB::table('customer_receivable_entries')->count()); // original + reversal, nothing deleted
        $this->actingAs($ctx['user'])->postJson("/api/v1/sales/invoices/{$ctx['invoice']}/cancel", ['reason' => 'Mistake'])->assertOk();
    }

    #[Test]
    public function ledger_entries_are_immutable(): void
    {
        $customer = $this->customer();
        $this->postedFor($customer, '1', '100.00');
        $entry = ReceivableEntry::query()->firstOrFail();

        $this->expectException(\LogicException::class);
        $entry->update(['amount' => '1.0000']);
    }

    #[Test]
    public function the_ledger_refuses_a_second_posting_of_the_same_source_and_a_wrong_currency(): void
    {
        $customer = $this->customer();
        $ledger = app(ReceivableLedger::class);
        $ledger->post($customer, EntryType::DebitAdjustment, '10.0000', 'LKR', 'customer_adjustment', 900, now());
        try {
            $ledger->post($customer, EntryType::DebitAdjustment, '10.0000', 'LKR', 'customer_adjustment', 900, now());
            $this->fail('duplicate accepted');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('LEDGER_DUPLICATE_SOURCE', $e->errorCode);
        }
        try {
            $ledger->post($customer, EntryType::DebitAdjustment, '10.0000', 'USD', 'customer_adjustment', 901, now());
            $this->fail('currency accepted');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('LEDGER_CURRENCY_MISMATCH', $e->errorCode);
        }
    }

    #[Test]
    public function a_credit_note_posts_reduces_the_invoice_and_cannot_post_twice_or_by_its_issuer(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '10', '100.00');
        $issuer = $this->arUser();
        $note = $this->issuedCreditNote($ctx, '4', $issuer);

        // The person who issued the note cannot be the one who posts it.
        $this->actingAs($issuer)->postJson(self::AR."/credit-notes/{$note}/post")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($this->userWithPermissions([]))->postJson(self::AR."/credit-notes/{$note}/post")->assertForbidden();

        $poster = $this->arUser();
        $posting = $this->actingAs($poster)->postJson(self::AR."/credit-notes/{$note}/post")->assertCreated();
        $posting->assertJsonPath('data.amount', '400.0000')->assertJsonPath('data.allocated_amount', '400.0000')->assertJsonPath('data.unallocated_amount', '0.0000');
        $this->assertSame('600.0000', $this->balance($customer));
        $this->assertSame('600.0000', $this->outstandingOf($ctx['invoice']));
        $this->assertSame('posted', DB::table('customer_credit_notes')->where('ulid', $note)->value('financial_posting_status'));

        $this->actingAs($poster)->postJson(self::AR."/credit-notes/{$note}/post")->assertStatus(409)->assertJsonPath('code', 'CREDIT_NOTE_ALREADY_POSTED');
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'credit_note')->count());

        // Reversal restores the invoice and the balance; nothing is deleted.
        $id = $posting->json('data.id');
        $this->actingAs($poster)->postJson(self::AR."/credit-postings/{$id}/reverse", ['reason' => 'Wrong note'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('1000.0000', $this->balance($customer));
        $this->assertSame('1000.0000', $this->outstandingOf($ctx['invoice']));
        $this->actingAs($poster)->postJson(self::AR."/credit-postings/{$id}/reverse", ['reason' => 'Again'])->assertStatus(409);
        $this->assertSame(1, DB::table('customer_allocations')->where('status', 'released')->count());
    }
}
