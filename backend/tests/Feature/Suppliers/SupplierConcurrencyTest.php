<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\Suppliers\Actions\ManageSupplierContacts;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierContact;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real concurrency: several OS processes use the supplier module at the same
 * moment against MySQL.
 *
 *  - Registering suppliers in a brand-new organisation (no numbering series yet)
 *    must create the series once and hand out unique, gap-free codes.
 *  - Making different contacts primary at once must leave exactly one active
 *    primary contact.
 *
 * The data is committed (workers must see it) and the audit log is append-only,
 * so the test database is rebuilt afterwards.
 */
#[Group('concurrency')]
class SupplierConcurrencyTest extends TestCase
{
    private const WORKERS = 6;

    private const PER_WORKER = 8;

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

    /**
     * @param  list<list<string>>  $jobs  each job: [task, user id, argument]
     * @return list<array<string, mixed>>
     */
    private function race(array $jobs): array
    {
        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
        ];
        $startAt = microtime(true) + 3.0;

        $processes = [];
        foreach ($jobs as [$task, $userId, $argument]) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/supplier-concurrency-worker.php'), (string) $startAt, $task, $userId, $argument],
                base_path(), $env, null, 120,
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

    #[Test]
    public function concurrent_registrations_get_unique_gap_free_codes_and_primary_contacts_stay_unique(): void
    {
        // A new organisation: no supplier series exists, so the first workers race to create it.
        $organization = Organization::factory()->create(['code' => 'CS'.strtoupper(substr(md5((string) microtime(true)), 0, 6))]);
        $user = User::factory()->for($organization)->create();
        $this->assertSame(0, DB::table('document_sequences')->where('organization_id', $organization->id)->count());

        $results = $this->race(array_fill(0, self::WORKERS, ['register', (string) $user->id, (string) self::PER_WORKER]));

        $codes = [];
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result, JSON_THROW_ON_ERROR));
            $codes = array_merge($codes, $result['codes']);
        }

        $total = self::WORKERS * self::PER_WORKER;
        $this->assertCount($total, $codes);
        $this->assertCount($total, array_unique($codes), 'Duplicate supplier codes were issued.');
        $expected = array_map(fn (int $n) => 'SUP-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT), range(1, $total));
        sort($codes);
        $this->assertSame($expected, $codes, 'The supplier series has gaps.');
        $this->assertSame(1, DB::table('document_sequences')->where('organization_id', $organization->id)->where('document_type', 'supplier_reference')->count());
        $this->assertSame($total, Supplier::query()->where('organization_id', $organization->id)->count());

        // Primary contact: six contacts, six processes each promoting a different one.
        $supplier = Supplier::query()->where('organization_id', $organization->id)->firstOrFail();
        $contacts = [];
        for ($i = 1; $i <= self::WORKERS; $i++) {
            $contacts[] = app(ManageSupplierContacts::class)->create($supplier, ['name' => "Contact {$i}"], false)->id;
        }
        $outcome = $this->race(array_map(fn (int $id) => ['primary', (string) $user->id, (string) $id], $contacts));

        foreach ($outcome as $result) {
            $this->assertTrue($result['ok'], json_encode($result, JSON_THROW_ON_ERROR));
        }
        $this->assertSame(1, SupplierContact::query()->where('supplier_id', $supplier->id)->where('is_primary', true)->where('is_active', true)->count());
    }
}
