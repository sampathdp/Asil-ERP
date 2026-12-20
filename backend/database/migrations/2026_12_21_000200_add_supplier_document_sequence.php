<?php

use App\Modules\System\Enums\DocumentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds the supplier reference numbering series to every EXISTING organisation.
 * (New environments get it from FoundationSeeder, which iterates DocumentType;
 * organisations created later are covered by SupplierCodeAllocator, which
 * creates a missing series on first use.) Idempotent: never overwrites a series
 * an administrator already configured.
 */
return new class extends Migration
{
    public function up(): void
    {
        $type = DocumentType::SupplierReference;
        $defaults = $type->defaults();

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            $exists = DB::table('document_sequences')
                ->where('organization_id', $organizationId)
                ->where('document_type', $type->value)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('document_sequences')->insert([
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
    }

    public function down(): void
    {
        $sequenceIds = DB::table('document_sequences')->where('document_type', DocumentType::SupplierReference->value)->pluck('id');
        DB::table('document_sequence_counters')->whereIn('document_sequence_id', $sequenceIds)->delete();
        DB::table('document_sequences')->whereIn('id', $sequenceIds)->delete();
    }
};
