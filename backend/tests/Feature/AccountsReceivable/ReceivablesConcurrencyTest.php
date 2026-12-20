<?php

namespace Tests\Feature\AccountsReceivable;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Real concurrency: several OS processes hit MySQL at the same moment. Whatever
 * the interleaving, a payment never funds more than it holds, an invoice is never
 * over-allocated, and a document posts to the ledger once.
 *
 * The data is committed (workers must see it), so the test database is rebuilt afterwards.
 */
#[Group('concurrency')]
class ReceivablesConcurrencyTest extends ArTestCase
{
    private const WORKERS = 5;

    /** Do not wrap this test in a transaction: worker processes must see committed rows. */
    public function refreshDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => $this->seeder]);
            RefreshDatabaseState::$migrated = true;
        }
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => $this->seeder]);

        parent::tearDown();
    }

    /**
     * @param  list<array{0: string, 1: int, 2: string}>  $jobs  task, user id, argument
     * @return list<array<string, mixed>>
     */
    private function race(array $jobs): array
    {
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];
        $startAt = microtime(true) + 3.0;
        $processes = [];
        foreach ($jobs as [$task, $userId, $argument]) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/ar-concurrency-worker.php'), (string) $startAt, $task, (string) $userId, $argument], base_path(), $env, null, 120);
            $process->start();
            $processes[] = $process;
        }
        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $results[] = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    /** @param list<array<string, mixed>> $results */
    private function winners(array $results): int
    {
        return count(array_filter($results, fn ($r) => $r['ok']));
    }

    private function assertInvariants(): void
    {
        $this->assertSame(0, DB::table('customer_invoice_receivables')->whereRaw('settled_amount + reserved_amount > total')->count(), 'an invoice was over-allocated');
        $this->assertSame(0, DB::table('customer_payments')->whereRaw('allocated_amount > amount')->count(), 'a payment funds more than it holds');
        $this->assertSame(0, DB::table('customer_invoice_receivables as i')->whereRaw("i.settled_amount <> COALESCE((SELECT SUM(a.amount) FROM customer_allocations a WHERE a.invoice_receivable_id = i.id AND a.status = 'applied'), 0)")->count(), 'invoice settled amount differs from its applied allocations');
        $this->assertSame(0, DB::table('customer_invoice_receivables as i')->whereRaw("i.reserved_amount <> COALESCE((SELECT SUM(a.amount) FROM customer_allocations a WHERE a.invoice_receivable_id = i.id AND a.status = 'planned'), 0)")->count(), 'invoice reserved amount differs from its planned allocations');
    }

    #[Test]
    public function one_invoice_posted_by_many_processes_creates_one_receivable(): void
    {
        $customer = $this->customer();
        $ctx = $this->issuedFor($customer, '3', '100.00');
        $user = $this->arUser();

        $results = $this->race(array_fill(0, self::WORKERS, ['post_invoice', $user->id, $ctx['invoice']]));

        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'sales_invoice')->count());
        $this->assertSame(1, DB::table('customer_invoice_receivables')->count());
        $this->assertSame('300.0000', $this->balance($customer));
    }

    #[Test]
    public function two_payments_competing_for_one_invoice_never_over_allocate_it(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '1', '100.00'); // owes 100
        $payments = [$this->verifiedCash($customer, '100.00'), $this->verifiedCash($customer, '100.00'), $this->verifiedCash($customer, '100.00')];
        $user = $this->arUser();

        $results = $this->race(array_map(fn (string $p) => ['allocate', $user->id, "{$p}|{$ctx['invoice']}|100.00"], $payments));

        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame('0.0000', $this->outstandingOf($ctx['invoice']));
        $this->assertSame('100.0000', DB::table('customer_allocations')->where('status', 'applied')->sum('amount') === null ? '0' : number_format((float) DB::table('customer_allocations')->where('status', 'applied')->sum('amount'), 4, '.', ''));
        $this->assertInvariants();
    }

    #[Test]
    public function one_payment_allocated_to_several_invoices_at_once_funds_no_more_than_it_holds(): void
    {
        $customer = $this->customer();
        $invoices = [];
        for ($i = 0; $i < 3; $i++) {
            $invoices[] = $this->postedFor($customer, '1', '100.00')['invoice'];
        }
        $payment = $this->verifiedCash($customer, '150.00');
        $user = $this->arUser();

        $results = $this->race(array_map(fn (string $inv) => ['allocate', $user->id, "{$payment}|{$inv}|100.00"], $invoices));

        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame('100.0000', DB::table('customer_payments')->value('allocated_amount'));
        $this->assertInvariants();
    }

    #[Test]
    public function one_payment_verified_by_many_processes_posts_once(): void
    {
        $customer = $this->customer();
        $this->postedFor($customer, '2', '100.00');
        $maker = $this->arUser();
        $payment = $this->payment($maker, $customer, '200.00');
        $this->actingAs($maker)->postJson(self::AR."/payments/{$payment}/submit")->assertOk();
        $cashier = $this->arUser();

        $results = $this->race(array_fill(0, self::WORKERS, ['verify', $cashier->id, $payment]));

        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'payment')->count());
        $this->assertSame('0.0000', $this->balance($customer));
    }

    #[Test]
    public function cheque_clearance_is_posted_once_and_a_clearance_racing_a_dishonour_stays_consistent(): void
    {
        $customer = $this->customer();
        $this->postedFor($customer, '5', '100.00');
        $cashier = $this->arUser();
        $make = function (string $number) use ($customer, $cashier): array {
            $maker = $this->arUser();
            $id = $this->payment($maker, $customer, '100.00', 'cheque', ['cheque' => ['cheque_number' => $number, 'bank_name' => 'BOC', 'cheque_date' => $this->today()]]);
            $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
            $this->actingAs($cashier)->postJson(self::AR."/payments/{$id}/verify")->assertOk();
            $cheque = $this->actingAs($cashier)->getJson(self::AR."/payments/{$id}")->json('data.cheque.id');
            $this->actingAs($cashier)->postJson(self::AR."/cheques/{$cheque}/deposit", ['deposit_account' => 'Main', 'deposited_on' => $this->today()])->assertOk();

            return [$id, $cheque];
        };
        [, $first] = $make('A-1');
        [, $second] = $make('A-2');

        // Duplicate clearance of the first cheque.
        $results = $this->race(array_fill(0, self::WORKERS, ['clear', $cashier->id, $first]));
        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'payment')->count());

        // Clearance and dishonour of the second at the same moment.
        $raced = $this->race([['clear', $cashier->id, $second], ['dishonour', $cashier->id, $second], ['clear', $cashier->id, $second], ['dishonour', $cashier->id, $second]]);
        $status = DB::table('customer_cheques')->where('ulid', $second)->value('status');
        // A dishonour that succeeded always wins. A dishonour that failed (for example a lock timeout the caller would retry) may leave the cheque cleared.
        $dishonourWon = ($raced[1]['ok'] ?? false) || ($raced[3]['ok'] ?? false);
        if ($dishonourWon) {
            $this->assertSame('dishonoured', $status, 'a successful dishonour must end as dishonoured: '.json_encode($raced));
        }
        $this->assertContains($status, ['dishonoured', 'cleared'], json_encode($raced));
        $paymentEntries = DB::table('customer_receivable_entries')->whereIn('entry_type', ['payment', 'reversal'])->get();
        $credits = $paymentEntries->where('entry_type', 'payment')->count();
        $reversals = $paymentEntries->where('entry_type', 'reversal')->count();
        $this->assertLessThanOrEqual(2, $credits);
        $this->assertLessThanOrEqual($credits, $reversals);
        // Receivable = invoice 500 - the first cheque (100) - the second cheque only while it stays cleared.
        $this->assertSame($status === 'cleared' ? '300.0000' : '400.0000', $this->balance($customer), json_encode($raced));
        $this->assertInvariants();
    }

    #[Test]
    public function one_credit_note_posted_by_many_processes_posts_once_and_adjustments_approve_once(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '10', '100.00');
        $issuer = $this->arUser();
        $note = $this->issuedCreditNote($ctx, '2', $issuer);
        $poster = $this->arUser();

        $results = $this->race(array_fill(0, self::WORKERS, ['post_credit', $poster->id, $note]));
        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'credit_note')->count());
        $this->assertSame(1, DB::table('customer_credit_postings')->count());
        $this->assertSame('800.0000', $this->balance($customer));
        $this->assertSame('800.0000', $this->outstandingOf($ctx['invoice']));
        $this->assertInvariants();

        $maker = $this->arUser();
        $adjustment = $this->actingAs($maker)->postJson(self::AR.'/adjustments', ['customer_id' => $customer->ulid, 'adjustment_type' => 'debit', 'amount' => '55.00', 'adjustment_date' => $this->today(), 'reason' => 'Late fee'])->assertCreated()->json('data.id');
        $approver = $this->arUser();
        $results = $this->race(array_fill(0, self::WORKERS, ['approve_adjustment', $approver->id, $adjustment]));
        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame('855.0000', $this->balance($customer));
    }

    #[Test]
    public function a_payment_reversed_by_many_processes_is_reversed_once(): void
    {
        $customer = $this->customer();
        $ctx = $this->postedFor($customer, '2', '100.00');
        $payment = $this->verifiedCash($customer, '200.00', [['invoice_id' => $ctx['invoice'], 'amount' => '200.00']]);
        $user = $this->arUser();

        $results = $this->race(array_fill(0, self::WORKERS, ['reverse_payment', $user->id, $payment]));

        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(1, DB::table('customer_receivable_entries')->where('entry_type', 'reversal')->count());
        $this->assertSame('200.0000', $this->balance($customer));
        $this->assertSame('200.0000', $this->outstandingOf($ctx['invoice']));
        $this->assertInvariants();
    }
}
