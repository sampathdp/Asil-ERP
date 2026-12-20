<?php

namespace App\Modules\Sales\Services;

use App\Modules\Organization\Models\Organization;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use App\Modules\System\Services\DocumentNumberGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Document numbers for sales documents. Call ensureSeries() BEFORE the transaction (ADR-037), next() inside it. */
final class SalesNumbers
{
    public function __construct(private readonly DocumentNumberGenerator $numbers) {}

    public function ensureSeries(int $organizationId, DocumentType $type): void
    {
        if (DocumentSequence::query()->where('organization_id', $organizationId)->where('document_type', $type)->exists()) {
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

    public function next(int $organizationId, DocumentType $type): string
    {
        return $this->numbers->next(Organization::query()->findOrFail($organizationId), $type);
    }
}
