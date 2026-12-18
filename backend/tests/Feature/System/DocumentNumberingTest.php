<?php

namespace Tests\Feature\System;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DocumentNumberingTest extends TestCase
{
    private function generator(): DocumentNumberGenerator
    {
        return app(DocumentNumberGenerator::class);
    }

    #[Test]
    public function numbers_are_sequential_padded_and_reset_yearly(): void
    {
        $org = $this->organization();

        $numbers = DB::transaction(fn () => [
            $this->generator()->next($org, DocumentType::Invoice, Carbon::parse('2026-12-31 10:00', 'Asia/Colombo')),
            $this->generator()->next($org, DocumentType::Invoice, Carbon::parse('2026-12-31 11:00', 'Asia/Colombo')),
            $this->generator()->next($org, DocumentType::Invoice, Carbon::parse('2027-01-01 09:00', 'Asia/Colombo')),
        ]);

        $this->assertSame(['INV-2026-000001', 'INV-2026-000002', 'INV-2027-000001'], $numbers);
    }

    #[Test]
    public function the_period_follows_the_organization_timezone_not_utc(): void
    {
        // 2026-12-31 20:00 UTC is already 2027-01-01 01:30 in Colombo.
        $number = DB::transaction(fn () => $this->generator()->next(
            $this->organization(), DocumentType::Quotation, Carbon::parse('2026-12-31 20:00', 'UTC'),
        ));

        $this->assertSame('QT-2027-000001', $number);
    }

    #[Test]
    public function non_resetting_series_keep_counting(): void
    {
        $org = $this->organization();

        $numbers = DB::transaction(fn () => [
            $this->generator()->next($org, DocumentType::ShopReference, Carbon::parse('2026-01-01')),
            $this->generator()->next($org, DocumentType::ShopReference, Carbon::parse('2030-01-01')),
        ]);

        $this->assertSame(['SHP-00001', 'SHP-00002'], $numbers);
    }

    #[Test]
    public function a_rolled_back_document_releases_its_number(): void
    {
        $org = $this->organization();

        try {
            DB::transaction(function () use ($org): void {
                $this->generator()->next($org, DocumentType::SalesOrder, Carbon::parse('2026-06-01'));
                throw new \RuntimeException('document save failed');
            });
        } catch (\RuntimeException) {
        }

        $number = DB::transaction(fn () => $this->generator()->next($org, DocumentType::SalesOrder, Carbon::parse('2026-06-01')));
        $this->assertSame('SO-2026-000001', $number);
    }

    #[Test]
    public function generating_outside_a_transaction_is_refused(): void
    {
        // RefreshDatabase wraps each test in a transaction; leave it temporarily.
        $level = DB::transactionLevel();
        for ($i = 0; $i < $level; $i++) {
            DB::commit();
        }

        try {
            $this->expectException(LogicException::class);
            $this->generator()->next($this->organization(), DocumentType::Invoice);
        } finally {
            for ($i = 0; $i < $level; $i++) {
                DB::beginTransaction();
            }
        }
    }

    #[Test]
    public function administrators_can_change_the_format_and_preview_the_next_number(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));
        $sequence = DocumentSequence::query()->where('document_type', DocumentType::Invoice)->firstOrFail();

        $this->putJson("/api/v1/document-sequences/{$sequence->ulid}", [
            'prefix' => 'ADS-INV',
            'format' => '{PREFIX}/{YY}{MM}/{SEQ}',
            'padding' => 4,
            'reset_period' => 'monthly',
        ])->assertOk()->assertJsonPath('data.next_number_preview', 'ADS-INV/'.now('Asia/Colombo')->format('ym').'/0001');

        $this->putJson("/api/v1/document-sequences/{$sequence->ulid}", [
            'prefix' => 'X', 'format' => '{PREFIX}-NOSEQ', 'padding' => 4, 'reset_period' => 'monthly',
        ])->assertStatus(422)->assertJsonValidationErrors('format');

        $this->assertDatabaseHas('audit_logs', ['event' => 'document_sequence.updated', 'auditable_id' => $sequence->id]);
    }
}
