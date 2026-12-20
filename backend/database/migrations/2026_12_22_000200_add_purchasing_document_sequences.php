<?php

use App\Modules\System\Enums\DocumentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adds the purchasing numbering series to every EXISTING organisation without
 * overwriting a configured series. Organisations created later are covered by
 * FoundationSeeder and, as a safety net, PurchasingNumbers::ensureSeries().
 */
return new class extends Migration
{
    /** @return list<DocumentType> */
    private function types(): array
    {
        return [
            DocumentType::PurchaseOrder, DocumentType::GoodsReceivedNote, DocumentType::SupplierInvoice,
            DocumentType::SupplierPayment, DocumentType::SupplierCreditNote,
        ];
    }

    public function up(): void
    {
        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            foreach ($this->types() as $type) {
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
        }
    }

    public function down(): void
    {
        foreach ($this->types() as $type) {
            $ids = DB::table('document_sequences')->where('document_type', $type->value)->pluck('id');
            DB::table('document_sequence_counters')->whereIn('document_sequence_id', $ids)->delete();
            DB::table('document_sequences')->whereIn('id', $ids)->delete();
        }
    }
};
