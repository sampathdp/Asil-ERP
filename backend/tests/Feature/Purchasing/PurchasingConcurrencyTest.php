<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

/**
 * Real concurrency: several OS processes act on the same purchasing documents
 * at the same moment against MySQL. Whatever the interleaving, a receipt posts
 * stock once, an invoice reaches the ledger once, a duplicate invoice number is
 * stored once, and payments never allocate more than an invoice's balance.
 *
 * The data is committed (workers must see it), so the test database is rebuilt
 * afterwards.
 */
#[Group('concurrency')]
class PurchasingConcurrencyTest extends PurchasingTestCase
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
            $process = new Process([PHP_BINARY, base_path('tests/Support/purchasing-concurrency-worker.php'), (string) $startAt, $task, (string) $userId, $argument], base_path(), $env, null, 120);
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

    private function successes(array $results): int
    {
        return count(array_filter($results, fn ($r) => $r['ok']));
    }

    #[Test]
    public function the_same_documents_raced_by_many_processes_post_and_allocate_exactly_once(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('CONC-A');
        [$order, $maker, $checker] = $this->approvedOrder($supplier, $warehouse, [[$product, '100', '10.00']]);
        $line = $this->lineIds($order, $maker)['CONC-A'];

        // --- goods received note: posted by five processes at once ---
        $grn = $this->approvedGrn($this->grnPayload($order, [[$line, '100']]), $maker, $checker);
        $results = $this->race(array_fill(0, self::WORKERS, ['grn-post', $checker->id, $grn]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(1, StockPosting::query()->count());
        $this->assertSame('100.0000', $this->onHand($product, $warehouse));

        // --- duplicate supplier invoice number created by five processes at once ---
        $payload = $this->invoicePayload($supplier, $order, $grn, $line);
        $results = $this->race(array_fill(0, self::WORKERS, ['invoice-create', $maker->id, base64_encode(json_encode($payload))]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(1, DB::table('supplier_invoices')->where('invoice_number', 'CONC-INV-1')->count());

        // --- the invoice posted by five processes at once ---
        $invoice = DB::table('supplier_invoices')->where('invoice_number', 'CONC-INV-1')->value('ulid');
        $this->actingAs($maker)->postJson("/api/v1/purchasing/supplier-invoices/{$invoice}/submit")->assertOk();
        $this->actingAs($checker)->postJson("/api/v1/purchasing/supplier-invoices/{$invoice}/approve")->assertOk();
        $results = $this->race(array_fill(0, self::WORKERS, ['invoice-post', $checker->id, $invoice]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(1, SupplierLedgerEntry::query()->count());

        // --- payments each trying to allocate the whole invoice: only one fits ---
        $paymentPayload = [
            'supplier_id' => $supplier, 'payment_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'amount' => '1000.00', 'method' => 'cash',
            'allocations' => [['invoice_id' => $invoice, 'amount' => '1000.00']],
        ];
        $results = $this->race(array_fill(0, self::WORKERS, ['payment-create', $maker->id, base64_encode(json_encode($paymentPayload))]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(1, DB::table('supplier_payment_allocations')->where('status', '!=', 'released')->count());

        // --- that payment posted by five processes at once ---
        $payment = DB::table('supplier_payments')->value('ulid');
        $this->actingAs($checker)->postJson("/api/v1/purchasing/supplier-payments/{$payment}/approve")->assertOk();
        $results = $this->race(array_fill(0, self::WORKERS, ['payment-post', $checker->id, $payment]));
        $this->assertSame(1, $this->successes($results), json_encode($results));
        $this->assertSame(2, SupplierLedgerEntry::query()->count());
        $this->assertSame('1000.0000', DB::table('supplier_invoices')->where('ulid', $invoice)->value('amount_settled'));
    }

    /** @return array<string, mixed> */
    private function invoicePayload(string $supplier, string $order, string $grn, string $line): array
    {
        return [
            'supplier_id' => $supplier, 'purchase_order_id' => $order, 'goods_received_note_ids' => [$grn],
            'invoice_number' => 'CONC-INV-1', 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'lines' => [['purchase_order_line_id' => $line, 'quantity' => '100', 'unit_price' => '10.00']],
        ];
    }
}
