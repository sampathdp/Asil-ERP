<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Suppliers module (Stage 2.2).
 *
 * - suppliers: organisation-owned register, six-state lifecycle, never deleted.
 * - supplier_status_history: append-only record of every lifecycle action.
 * - supplier_contacts: many per supplier; at most one ACTIVE primary, enforced
 *   by a unique index on a generated column.
 * - supplier_documents: references to Files-module records (no binaries here);
 *   "removing" a document stamps removed_at, the upload history stays.
 * - supplier_terms: append-only, effective-dated commercial terms (including
 *   the transaction currency). Purchasing will reference the row in force.
 * - supplier_bank_accounts: permission-protected; number and IBAN encrypted.
 * - supplier_accounts + supplier_ledger_entries: the payables sub-ledger
 *   foundation. Entries are append-only (model guard + triggers, like the
 *   audit log) and each one names its source document; corrections are
 *   reversals. There is no balance column: balances are derived from entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_suppliers_organization')
                ->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 191);
            $table->string('supplier_type', 30);
            $table->string('business_registration_number', 60)->nullable();
            $table->string('tax_registration_number', 60)->nullable();
            $table->string('contact_person', 150)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('secondary_phone', 30)->nullable();
            $table->string('website', 191)->nullable();
            $table->string('address_line1', 191)->nullable();
            $table->string('address_line2', 191)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state_region', 100)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->char('country_code', 2);
            $table->text('notes')->nullable();
            $table->text('internal_description')->nullable();
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()
                ->constrained('users', 'id', 'fk_suppliers_submitted_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()
                ->constrained('users', 'id', 'fk_suppliers_approved_by')->nullOnDelete();
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_suppliers_created_by')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()
                ->constrained('users', 'id', 'fk_suppliers_updated_by')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_suppliers_org_code');
            // NULL registration numbers never collide; a number is unique per country.
            $table->unique(['organization_id', 'country_code', 'business_registration_number'], 'uq_suppliers_org_country_br');
            $table->index(['organization_id', 'status', 'name'], 'idx_suppliers_org_status_name');
            $table->index(['organization_id', 'supplier_type'], 'idx_suppliers_org_type');
            $table->index(['organization_id', 'country_code', 'city'], 'idx_suppliers_org_country_city');
            $table->index(['organization_id', 'created_at'], 'idx_suppliers_org_created');
        });

        Schema::create('supplier_status_history', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_id')
                ->constrained('suppliers', 'id', 'fk_supplier_status_history_supplier')->restrictOnDelete();
            $table->string('action', 30);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('reason', 500)->nullable();
            $table->foreignId('performed_by')->nullable()
                ->constrained('users', 'id', 'fk_supplier_status_history_user')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['supplier_id', 'created_at'], 'idx_supplier_status_history_time');
        });

        Schema::create('supplier_contacts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_id')
                ->constrained('suppliers', 'id', 'fk_supplier_contacts_supplier')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('designation', 100)->nullable();
            $table->string('department', 100)->nullable();
            $table->string('email', 191)->nullable();
            $table->string('mobile', 30)->nullable();
            $table->string('office_phone', 30)->nullable();
            $table->string('whatsapp_number', 30)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
            // Non-NULL only for the active primary contact, so the unique index
            // below allows exactly one per supplier (inactive/non-primary rows are NULL).
            $table->unsignedBigInteger('active_primary_supplier_id')
                ->virtualAs('CASE WHEN is_primary = 1 AND is_active = 1 THEN supplier_id END')->nullable();
            $table->timestamps();

            $table->unique('active_primary_supplier_id', 'uq_supplier_contacts_one_active_primary');
            $table->index(['supplier_id', 'is_active', 'name'], 'idx_supplier_contacts_supplier');
        });

        Schema::create('supplier_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_id')
                ->constrained('suppliers', 'id', 'fk_supplier_documents_supplier')->restrictOnDelete();
            $table->foreignId('file_record_id')
                ->constrained('file_records', 'id', 'fk_supplier_documents_file')->restrictOnDelete();
            $table->string('document_type', 40);
            $table->string('title', 150)->nullable();
            $table->string('notes', 500)->nullable();
            $table->date('expires_on')->nullable();
            $table->foreignId('attached_by')->nullable()
                ->constrained('users', 'id', 'fk_supplier_documents_attached_by')->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()
                ->constrained('users', 'id', 'fk_supplier_documents_removed_by')->nullOnDelete();
            $table->string('removal_reason', 500)->nullable();
            // The same stored file cannot be attached twice to one supplier at the same time.
            $table->unsignedBigInteger('active_file_record_id')
                ->virtualAs('CASE WHEN removed_at IS NULL THEN file_record_id END')->nullable();
            $table->timestamps();

            $table->unique(['supplier_id', 'active_file_record_id'], 'uq_supplier_documents_active_file');
            $table->index(['supplier_id', 'removed_at', 'document_type'], 'idx_supplier_documents_supplier');
        });

        Schema::create('supplier_terms', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_id')
                ->constrained('suppliers', 'id', 'fk_supplier_terms_supplier')->restrictOnDelete();
            $table->date('effective_from');
            $table->string('payment_terms_type', 30);
            $table->unsignedSmallInteger('credit_period_days')->nullable();
            $table->decimal('credit_limit', 19, 4)->nullable();
            $table->unsignedSmallInteger('payment_due_days')->nullable();
            $table->char('currency_code', 3);
            $table->string('default_payment_method', 30)->nullable();
            $table->string('payment_instructions', 1000)->nullable();
            $table->string('payment_terms_notes', 1000)->nullable();
            $table->string('delivery_terms', 1000)->nullable();
            $table->text('general_conditions')->nullable();
            $table->text('internal_remarks')->nullable();
            $table->string('change_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_supplier_terms_created_by')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['supplier_id', 'effective_from', 'id'], 'idx_supplier_terms_effective');
        });

        Schema::create('supplier_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_id')
                ->constrained('suppliers', 'id', 'fk_supplier_bank_accounts_supplier')->restrictOnDelete();
            $table->string('account_name', 150);
            $table->string('bank_name', 150);
            $table->string('branch_name', 150)->nullable();
            // Encrypted by the model (APP_KEY); only the last four digits are kept in clear for masking.
            $table->text('account_number');
            $table->string('account_number_last4', 4);
            $table->string('swift_code', 20)->nullable();
            $table->text('iban')->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('active_default_supplier_id')
                ->virtualAs('CASE WHEN is_default = 1 AND is_active = 1 THEN supplier_id END')->nullable();
            $table->timestamps();

            $table->unique('active_default_supplier_id', 'uq_supplier_bank_one_active_default');
            $table->index(['supplier_id', 'is_active'], 'idx_supplier_bank_supplier');
        });

        Schema::create('supplier_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_supplier_accounts_organization')->restrictOnDelete();
            $table->foreignId('supplier_id')
                ->constrained('suppliers', 'id', 'fk_supplier_accounts_supplier')->restrictOnDelete();
            $table->string('account_reference', 40);
            $table->char('currency_code', 3);
            $table->string('status', 20);
            $table->text('internal_notes')->nullable();
            $table->timestamps();

            $table->unique('supplier_id', 'uq_supplier_accounts_supplier');
            $table->unique(['organization_id', 'account_reference'], 'uq_supplier_accounts_org_reference');
        });

        Schema::create('supplier_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_supplier_ledger_organization')->restrictOnDelete();
            $table->foreignId('supplier_account_id')
                ->constrained('supplier_accounts', 'id', 'fk_supplier_ledger_account')->restrictOnDelete();
            $table->string('entry_type', 30);
            $table->string('direction', 6);
            $table->decimal('amount', 19, 4);
            $table->char('currency_code', 3);
            $table->date('entry_date');
            // Every entry names the document that caused it; there are no free-standing entries.
            $table->string('source_type', 50);
            $table->unsignedBigInteger('source_id');
            $table->string('source_reference', 60)->nullable();
            $table->foreignId('reverses_entry_id')->nullable()->unique('uq_supplier_ledger_reverses')
                ->constrained('supplier_ledger_entries', 'id', 'fk_supplier_ledger_reverses')->restrictOnDelete();
            $table->string('description', 500)->nullable();
            $table->foreignId('posted_by')->nullable()
                ->constrained('users', 'id', 'fk_supplier_ledger_posted_by')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'source_type', 'source_id', 'entry_type'], 'uq_supplier_ledger_source');
            $table->index(['supplier_account_id', 'entry_date', 'id'], 'idx_supplier_ledger_account_date');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE supplier_terms ADD CONSTRAINT chk_supplier_terms_credit CHECK (credit_limit IS NULL OR credit_limit >= 0)');
            DB::statement("ALTER TABLE supplier_ledger_entries ADD CONSTRAINT chk_supplier_ledger_amount CHECK (amount > 0 AND direction IN ('debit', 'credit'))");

            if (config('erp.audit.db_triggers')) {
                foreach (['supplier_ledger_entries', 'supplier_status_history', 'supplier_terms'] as $tableName) {
                    DB::unprepared("
                        CREATE TRIGGER trg_{$tableName}_no_update BEFORE UPDATE ON {$tableName}
                        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$tableName} is append-only'
                    ");
                    DB::unprepared("
                        CREATE TRIGGER trg_{$tableName}_no_delete BEFORE DELETE ON {$tableName}
                        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$tableName} is append-only'
                    ");
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (['supplier_ledger_entries', 'supplier_status_history', 'supplier_terms'] as $tableName) {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$tableName}_no_update");
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$tableName}_no_delete");
            }
        }

        Schema::dropIfExists('supplier_ledger_entries');
        Schema::dropIfExists('supplier_accounts');
        Schema::dropIfExists('supplier_bank_accounts');
        Schema::dropIfExists('supplier_terms');
        Schema::dropIfExists('supplier_documents');
        Schema::dropIfExists('supplier_contacts');
        Schema::dropIfExists('supplier_status_history');
        Schema::dropIfExists('suppliers');
    }
};
