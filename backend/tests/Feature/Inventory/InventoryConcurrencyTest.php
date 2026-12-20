<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Actions\ManageStockTransfers;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Real concurrency: several OS processes post stock at the same moment against
 * MySQL. Row locks (document, products, cost pools, balances in a fixed order)
 * must keep balances and cost pools equal to the ledger, never let stock go
 * below zero and never post one document twice.
 *
 * The data is committed (workers must see it), and posted ledger rows cannot
 * be deleted, so the test database is rebuilt afterwards.
 */
#[Group('concurrency')]
class InventoryConcurrencyTest extends TestCase
{
    use BuildsInventory;

    private const WORKERS = 6;

    /**
     * Do not wrap this test in a transaction: worker processes must see committed rows.
     */
    public function refreshDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => $this->seeder]);
            RefreshDatabaseState::$migrated = true;
        }
    }

    protected function tearDown(): void
    {
        // Leave a pristine, seeded database for the transactional tests that follow.
        $this->artisan('migrate:fresh', ['--seed' => true, '--seeder' => $this->seeder]);

        parent::tearDown();
    }

    #[Test]
    public function concurrent_decreases_never_take_stock_below_zero(): void
    {
        $warehouse = $this->makeWarehouse('CC1');
        $product = $this->makeProduct('CC-LIMITED');
        $this->stockIn($warehouse, $product, '10', '7.3333');

        // Eight adjustments each want 3 of the 10 units: only three can succeed.
        $ids = [];
        for ($i = 0; $i < 8; $i++) {
            $ids[] = $this->submittedDecrease($warehouse, [$product], '3')->id;
        }
        $results = $this->race(array_map(fn (int $id) => ['approve-adjustment', $id], $ids));

        $this->assertSame(3, $this->countOk($results), json_encode($results, JSON_THROW_ON_ERROR));
        $this->assertSame(array_fill(0, 5, 'INSUFFICIENT_STOCK'), array_values(array_filter(array_column($results, 'code'))));
        $this->assertSame('1.0000', $this->onHand($product, $warehouse));
        $this->assertSame(3, StockAdjustment::query()->where('status', 'posted')->count());
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function one_document_approved_by_many_processes_is_posted_once(): void
    {
        $warehouse = $this->makeWarehouse('CC2');
        $product = $this->makeProduct('CC-ONCE');
        $this->stockIn($warehouse, $product, '10', '5');
        $adjustment = $this->submittedDecrease($warehouse, [$product], '2');

        $results = $this->race(array_fill(0, self::WORKERS, ['approve-adjustment', $adjustment->id]));

        $this->assertSame(1, $this->countOk($results), json_encode($results, JSON_THROW_ON_ERROR));
        $this->assertSame(array_fill(0, self::WORKERS - 1, 'ADJUSTMENT_ALREADY_POSTED'), array_values(array_filter(array_column($results, 'code'))));
        $this->assertSame(1, StockPosting::query()->where('posting_type', 'adjustment')->count());
        $this->assertSame('8.0000', $this->onHand($product, $warehouse));

        $batch = $this->submittedBatch($warehouse, [[$this->makeProduct('CC-OPEN'), '4', '9']]);
        $results = $this->race(array_fill(0, self::WORKERS, ['post-opening-stock', $batch->id]));
        $this->assertSame(1, $this->countOk($results), json_encode($results, JSON_THROW_ON_ERROR));
        $this->assertSame(array_fill(0, self::WORKERS - 1, 'OPENING_STOCK_ALREADY_POSTED'), array_values(array_filter(array_column($results, 'code'))));
        $this->assertSame(1, StockPosting::query()->where('source_ulid', $batch->ulid)->count());
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function postings_over_the_same_products_in_different_warehouses_keep_one_consistent_cost_pool(): void
    {
        $north = $this->makeWarehouse('CCN');
        $south = $this->makeWarehouse('CCS');
        $east = $this->makeWarehouse('CCE');
        $first = $this->makeProduct('CC-POOL-A');
        $second = $this->makeProduct('CC-POOL-B');
        foreach ([$north, $south] as $warehouse) {
            $this->stockIn($warehouse, $first, '20', '10.1');
            $this->stockIn($warehouse, $second, '20', '3.37');
        }

        // Adjustments list the products in opposite orders; transfers and
        // adjustments compete for the same pools. Fixed lock order: no deadlock.
        $jobs = [];
        $jobs[] = ['approve-adjustment', $this->submittedDecrease($north, [$first, $second], '3')->id];
        $jobs[] = ['approve-adjustment', $this->submittedDecrease($south, [$second, $first], '3')->id];
        $jobs[] = ['approve-adjustment', $this->submittedDecrease($north, [$second, $first], '2')->id];
        $jobs[] = ['dispatch-transfer', $this->approvedTransfer($north, $east, [$first, $second], '4')->id];
        $jobs[] = ['dispatch-transfer', $this->approvedTransfer($south, $east, [$second, $first], '4')->id];
        $jobs[] = ['approve-adjustment', $this->submittedDecrease($south, [$first, $second], '2')->id];

        $results = $this->race($jobs);

        $this->assertSame(count($jobs), $this->countOk($results), json_encode($results, JSON_THROW_ON_ERROR));
        foreach ([$first, $second] as $product) {
            $this->assertSame('11.0000', $this->onHand($product, $north)); // 20 - 3 - 2 - 4 dispatched
            $this->assertSame('11.0000', $this->onHand($product, $south)); // 20 - 3 - 2 - 4 dispatched
            $this->assertSame('0.0000', $this->onHand($product, $east)); // 8 in transit, not received
            $this->assertSame('30.0000', $this->pool($product)['quantity']); // 40 - 10 adjusted; in transit stays in the pool
        }
        $this->assertLedgerReconciles();
    }

    /**
     * Starts every job in its own PHP process; all begin posting at the same instant.
     *
     * @param  list<array{0: string, 1: int}>  $jobs  action, document id
     * @return list<array{ok: bool, code: string|null, message?: string}>
     */
    private function race(array $jobs): array
    {
        $approver = $this->inventoryUser([
            INV::ADJUSTMENTS_APPROVE, INV::POST_OPENING_STOCK, INV::TRANSFERS_DISPATCH,
        ]);
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
        ];
        // Give every process time to boot before the shared start instant.
        $startAt = sprintf('%.6F', microtime(true) + 4);

        $processes = [];
        foreach ($jobs as [$action, $id]) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/post-stock-concurrently.php'), $startAt, $action, (string) $id, (string) $approver->id],
                base_path(),
                $env,
                null,
                180,
            );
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

    /**
     * @param  list<array{ok: bool}>  $results
     */
    private function countOk(array $results): int
    {
        return count(array_filter($results, fn (array $result) => $result['ok']));
    }

    /**
     * @param  list<Product>  $products
     */
    private function submittedDecrease(Warehouse $warehouse, array $products, string $quantity): StockAdjustment
    {
        $actions = app(ManageStockAdjustments::class);
        $creator = $this->creator();
        $adjustment = $actions->create($creator, $warehouse, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), AdjustmentReason::CountVariance, null);
        foreach ($products as $product) {
            $actions->addLine($adjustment, ['product_id' => $product->ulid, 'direction' => 'decrease', 'quantity' => $quantity]);
        }

        return $actions->submit($creator, $adjustment);
    }

    /**
     * @param  list<Product>  $products
     */
    private function approvedTransfer(Warehouse $source, Warehouse $destination, array $products, string $quantity): StockTransfer
    {
        $actions = app(ManageStockTransfers::class);
        $creator = $this->creator();
        $transfer = $actions->create($creator, $source, $destination, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), null);
        foreach ($products as $product) {
            $actions->addLine($transfer, ['product_id' => $product->ulid, 'quantity' => $quantity]);
        }
        $actions->submit($creator, $transfer);

        return $actions->approve($creator, $transfer);
    }

    private ?User $creatorUser = null;

    private function creator(): User
    {
        return $this->creatorUser ??= $this->inventoryUser([INV::ADJUSTMENTS_CREATE, INV::TRANSFERS_CREATE, INV::TRANSFERS_APPROVE]);
    }
}
