<?php

namespace Tests\Feature\Sales;

use App\Modules\Inventory\Models\StockReservation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Real concurrency: several OS processes reserve stock at the same moment
 * against MySQL. Whatever the interleaving, reserved quantity never exceeds
 * stock on hand, and one order reserved by many processes is reserved once.
 *
 * The data is committed (workers must see it), so the test database is rebuilt afterwards.
 */
#[Group('concurrency')]
class SalesConcurrencyTest extends SalesTestCase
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
    public function competing_orders_never_reserve_more_than_the_stock_on_hand(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('CONC-S');
        $this->stockIn($warehouse, $product, '10', '50.00');
        $customer = $this->customer();

        $orders = [];
        $checker = null;
        for ($i = 0; $i < self::WORKERS; $i++) {
            [$orders[], , $checker] = $this->approvedOrder($customer, $warehouse, [[$product, '4']]);
        }

        // Five orders of 4 against 10 on hand, reserved at the same moment.
        $results = $this->race(array_map(fn (string $id) => ['reserve', $checker->id, $id], $orders));
        $this->assertCount(self::WORKERS, array_filter($results, fn ($r) => $r['ok']), json_encode($results));

        $reserved = StockReservation::query()->get()->sum(fn (StockReservation $r) => (float) $r->outstanding()->toScale(4)->__toString());
        $this->assertSame(10.0, $reserved);
        $this->assertSame('10.0000', $this->onHand($product, $warehouse));
        $this->assertSame(0, StockReservation::query()->whereRaw('quantity_released + quantity_consumed > quantity')->count());

    }

    #[Test]
    public function one_order_reserved_by_many_processes_at_once_is_reserved_once(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('CONC-S');
        $this->stockIn($warehouse, $product, '10', '50.00');
        [$single, , $checker] = $this->approvedOrder($this->customer(), $warehouse, [[$product, '4']]);
        $this->race(array_fill(0, self::WORKERS, ['reserve', $checker->id, $single]));
        $this->assertSame('4.0000', StockReservation::query()->sole()->quantity);
    }

    #[Test]
    public function one_dispatch_posted_by_many_processes_moves_stock_once(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('CONC-D');
        $this->stockIn($warehouse, $product, '10', '50.00');
        [$order, , $checker] = $this->approvedOrder($this->customer(), $warehouse, [[$product, '6']]);
        $this->actingAs($checker)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $line = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');
        $dispatch = $this->actingAs($checker)->postJson('/api/v1/sales/dispatches', ['sales_order_id' => $order, 'dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['order_line_id' => $line, 'quantity' => '4']]])->assertCreated()->json('data.id');

        $results = $this->race(array_fill(0, self::WORKERS, ['post_dispatch', $checker->id, $dispatch]));

        $this->assertCount(1, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $this->assertSame('6.0000', $this->onHand($product, $warehouse));
        $this->assertSame(1, DB::table('stock_movements')->where('movement_type', 'sales_dispatch')->count());
    }

    #[Test]
    public function competing_invoices_never_bill_more_than_was_dispatched(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('CONC-I');
        $this->stockIn($warehouse, $product, '10', '50.00');
        [$order, , $checker] = $this->approvedOrder($this->customer(), $warehouse, [[$product, '6']]);
        $this->actingAs($checker)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $line = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');
        $dispatch = $this->actingAs($checker)->postJson('/api/v1/sales/dispatches', ['sales_order_id' => $order, 'dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['order_line_id' => $line, 'quantity' => '5']]])->assertCreated()->json('data.id');
        $this->actingAs($checker)->postJson("/api/v1/sales/dispatches/{$dispatch}/post")->assertOk();
        $dispatchLine = $this->getJson("/api/v1/sales/dispatches/{$dispatch}")->json('data.lines.0.id');

        // Five invoices of 2 against 5 dispatched: exactly two may win.
        $results = $this->race(array_fill(0, self::WORKERS, ['invoice', $checker->id, "{$order}|{$dispatchLine}|2"]));

        $this->assertCount(2, array_filter($results, fn ($r) => $r['ok']), json_encode($results));
        $this->assertEquals(4.0, (float) DB::table('sales_invoice_items')->sum('quantity'));
        $this->assertSame(0, DB::table('sales_order_items')->whereRaw('quantity_invoiced > quantity_dispatched')->count());
    }
}
