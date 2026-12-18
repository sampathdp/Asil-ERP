<?php

namespace Tests\Feature\System;

use App\Modules\Organization\Models\Organization;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real concurrency: several OS processes allocate numbers from the same series
 * at the same time against MySQL. Every number must be unique and the series
 * gap-free. This test commits data (no wrapping transaction) and cleans up.
 */
#[Group('concurrency')]
class DocumentNumberConcurrencyTest extends TestCase
{
    private const WORKERS = 6;

    private const PER_WORKER = 25;

    private ?Organization $organization = null;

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
        if ($this->organization !== null) {
            $sequenceIds = DocumentSequence::query()->where('organization_id', $this->organization->id)->pluck('id');
            DB::table('document_sequence_counters')->whereIn('document_sequence_id', $sequenceIds)->delete();
            DB::table('document_sequences')->whereIn('id', $sequenceIds)->delete();
            DB::table('organizations')->where('id', $this->organization->id)->delete();
        }

        parent::tearDown();
    }

    #[Test]
    public function concurrent_processes_never_receive_duplicate_numbers(): void
    {
        $this->organization = Organization::factory()->create(['code' => 'CC'.Str::upper(Str::random(6))]);
        $sequence = new DocumentSequence([
            'document_type' => DocumentType::Invoice,
            'name' => 'Invoice',
            'prefix' => 'CC',
            'format' => '{PREFIX}-{SEQ}',
            'padding' => 5,
            'reset_period' => 'never',
            'is_active' => true,
        ]);
        $sequence->organization_id = $this->organization->id;
        $sequence->save();

        $env = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => (string) config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
        ];

        $processes = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $process = new Process(
                [PHP_BINARY, base_path('tests/Support/allocate-document-numbers.php'), (string) $this->organization->id, 'invoice', (string) self::PER_WORKER],
                base_path(),
                $env,
                null,
                120,
            );
            $process->start();
            $processes[] = $process;
        }

        $numbers = [];
        foreach ($processes as $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
            $numbers = array_merge($numbers, json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR));
        }

        $total = self::WORKERS * self::PER_WORKER;
        $this->assertCount($total, $numbers);
        $this->assertCount($total, array_unique($numbers), 'Duplicate document numbers were issued.');

        $expected = array_map(fn (int $n) => 'CC-'.str_pad((string) $n, 5, '0', STR_PAD_LEFT), range(1, $total));
        sort($numbers);
        $this->assertSame($expected, $numbers, 'The series has gaps.');
    }
}
