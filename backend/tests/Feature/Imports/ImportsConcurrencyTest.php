<?php

namespace Tests\Feature\Imports;

use App\Modules\Inventory\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Real concurrency: several OS processes act on the same import documents at
 * the same moment against MySQL. A landed cost reaches the stock ledger once, a
 * receipt links to one shipment once, and shipment numbers never repeat.
 *
 * The data is committed (workers must see it), so the test database is rebuilt afterwards.
 */
#[Group('concurrency')]
class ImportsConcurrencyTest extends ImportsTestCase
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
            $process = new Process([PHP_BINARY, base_path('tests/Support/imports-concurrency-worker.php'), (string) $startAt, $task, (string) $userId, $argument], base_path(), $env, null, 120);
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
    private function successes(array $results): int
    {
        return count(array_filter($results, fn ($r) => $r['ok']));
    }

    #[Test]
    public function the_same_import_documents_raced_by_many_processes_change_state_exactly_once(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);

        // --- the same receipt linked to the shipment by five processes at once ---
        $payload = $this->grnPayload($s['order'], [[$s['lines'][$s['products']['A']->part_number], '100']]);
        $grn = $this->approvedGrn($payload, $s['maker'], $s['checker']);
        $results = $this->race(array_fill(0, self::WORKERS, ['grn-link', $s['maker']->id, "{$s['shipment']}:{$grn}"]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(1, DB::table('import_shipment_grn_links')->count());

        $this->actingAs($s['checker'])->postJson("/api/v1/purchasing/goods-received-notes/{$grn}/post")->assertOk();
        $this->move($s['shipment'], $s['maker'], 'partially_received');

        // --- landed cost posted by five processes at once ---
        $this->charge($s, 'INTL_FREIGHT', '10000', ['allocation_method' => 'value']);
        $base = self::BASE."/shipments/{$s['shipment']}/landed-costs";
        $calc = $this->actingAs($s['maker'])->postJson($base)->assertCreated()->json('data.id');
        $this->actingAs($s['maker'])->postJson("{$base}/{$calc}/submit")->assertOk();
        $this->actingAs($s['checker'])->postJson("{$base}/{$calc}/approve")->assertOk();
        $movements = StockMovement::query()->count();

        $results = $this->race(array_fill(0, self::WORKERS, ['landed-post', $s['checker']->id, "{$s['shipment']}:{$calc}"]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(1, DB::table('import_landed_cost_postings')->where('kind', 'post')->count());
        $this->assertSame($movements + 1, StockMovement::query()->count());
        $this->assertSame('posted', DB::table('import_landed_cost_calculations')->where('ulid', $calc)->value('status'));

        // --- shipment numbers allocated by five processes at once never repeat ---
        $create = base64_encode(json_encode($this->shipmentPayload($s['supplier'], $s['warehouse'])));
        $before = DB::table('import_shipments')->count();
        $results = $this->race(array_fill(0, self::WORKERS, ['shipment-create', $s['maker']->id, $create]));
        $this->assertSame(self::WORKERS, $this->successes($results), json_encode($results));
        $this->assertSame($before + self::WORKERS, DB::table('import_shipments')->count());
        $this->assertSame(DB::table('import_shipments')->count(), DB::table('import_shipments')->distinct()->count('number'));
    }
}
