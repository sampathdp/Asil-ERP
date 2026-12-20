<?php

namespace App\Modules\Suppliers\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Allocates supplier codes from the supplier_reference document series.
 *
 * Environments created before Stage 2.2, and organisations created after the
 * seeder ran, may not have the series yet; it is created on first use from the
 * type defaults (never overwriting a series an administrator configured). The
 * insert ignores a concurrent duplicate, then the normal row-locked allocation
 * guarantees unique, gap-free codes. next() must run inside the supplier's transaction.
 */
final class SupplierCodeAllocator
{
    public function __construct(private readonly DocumentNumberGenerator $numbers) {}

    public function next(Organization $organization): string
    {
        $this->ensureSeries($organization);

        return $this->numbers->next($organization, DocumentType::SupplierReference);
    }

    /**
     * Creates the series when it is missing. Call it BEFORE opening the
     * transaction that saves the supplier: the insert then commits at once and
     * holds no lock while concurrent registrations queue on the row lock taken
     * by next() (an INSERT inside the transaction deadlocks with that lock).
     */
    public function ensureSeries(Organization $organization): void
    {
        $type = DocumentType::SupplierReference;

        $exists = DocumentSequence::query()
            ->where('organization_id', $organization->id)
            ->where('document_type', $type)
            ->exists();

        if (! $exists) {
            $defaults = $type->defaults();
            DB::table('document_sequences')->insertOrIgnore([
                'ulid' => (string) Str::ulid(),
                'organization_id' => $organization->id,
                'document_type' => $type->value,
                'name' => $type->label(),
                'prefix' => $defaults['prefix'],
                'format' => $defaults['format'],
                'padding' => $defaults['padding'],
                'reset_period' => $defaults['reset_period'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
