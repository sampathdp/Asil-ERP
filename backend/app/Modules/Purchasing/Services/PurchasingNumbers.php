<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Document numbers for purchasing documents. The series row is created for any
 * organisation on first use (not only the seeded one); call ensureSeries()
 * BEFORE opening the transaction, as for supplier codes (ADR-037), then next()
 * inside it.
 */
final class PurchasingNumbers
{
    public function __construct(private readonly DocumentNumberGenerator $numbers) {}

    public function ensureSeries(int $organizationId, DocumentType $type): void
    {
        $exists = DocumentSequence::query()
            ->where('organization_id', $organizationId)
            ->where('document_type', $type)
            ->exists();
        if ($exists) {
            return;
        }

        $defaults = $type->defaults();
        DB::table('document_sequences')->insertOrIgnore([
            'ulid' => (string) Str::ulid(),
            'organization_id' => $organizationId,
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

    /** Must run inside the transaction that saves the document. */
    public function next(int $organizationId, DocumentType $type): string
    {
        return $this->numbers->next(Organization::query()->findOrFail($organizationId), $type);
    }
}
