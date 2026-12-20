<?php

namespace Tests\Feature\CustomerReturns;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Real concurrency against MySQL: competing returns never claim more than was invoiced,
 * and one inspected return posted by many processes reaches stock once.
 * Data is committed, so the test database is rebuilt afterwards.
 */
#[Group('concurrency')]
class CustomerReturnConcurrencyTest extends ReturnsTestCase
{
    private const WORKERS = 5;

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
     * @param  list<array{0: string, 1: int, 2: string}>  $jobs
     * @return list<array<string, mixed>>
     */
    private function race(array $jobs): array
    {
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => (string) config('database.connections.mysql.database'), 'CACHE_STORE' => 'array'];
        $startAt = microtime(true) + 3.0;
        $processes = [];
        foreach ($jobs as [$task, $userId, $argument]) {
            $process = new Process([PHP_BINARY, base_path('tests/Support/sales-concurrency-worker.php'), (string) $startAt, $task, (string) $userId, $argument], base_path(), $env, null, 120);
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

    #[Test]
    public function competing_returns_never_claim_more_than_was_invoiced(): void
    {
        $ctx = $this->issuedInvoice();
        $user = $this->returnsUser();
        $reason = $this->reasonId($user);

        // Five returns of 3 against 10 invoiced: exactly three fit.
        $results = $this->race(array_fill(0, self::WORKERS, ['create_return', $user->id, "{$ctx['invoice']}|{$ctx['line']}|3|{$reason}"]));
        $this->assertCount(3, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        foreach (array_filter($results, fn ($r) => ! $r['ok']) as $failed) {
            $this->assertSame('OVER_RETURN', $failed['code']);
        }
        $this->assertSame('9.0000', DB::table('sales_invoice_items')->value('quantity_returned'));
        $this->assertSame(0, DB::table('sales_invoice_items')->whereRaw('quantity_returned > quantity')->count());
    }

    #[Test]
    public function one_return_posted_by_many_processes_reaches_stock_once(): void
    {
        $ctx = $this->issuedInvoice();
        [$id, $line] = $this->receivedReturn($ctx, '4');
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '0', 'dispositions' => [['disposition' => 'restock', 'quantity' => '4']]]]])->assertOk();
        $poster = $this->returnsUser();

        $results = $this->race(array_fill(0, self::WORKERS, ['dispose_return', $poster->id, $id]));
        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $this->assertSame(1, DB::table('stock_postings')->where('posting_type', 'customer_return')->count());
        $this->assertSame(1, DB::table('stock_movements')->where('movement_type', 'customer_return')->count());
        $this->assertSame('14.0000', number_format((float) DB::table('stock_balances')->sum('quantity_on_hand'), 4, '.', ''));
    }
}
