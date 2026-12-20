<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.8 Accounts Receivable.
 *
 * - customer_receivable_entries is THE customer subledger: append-only (model
 *   guard + triggers like the audit tables), one row per financial event, a
 *   source document can post a given entry type once (unique key). Balances are
 *   always derived from it (SUM debit - SUM credit); no balance column exists.
 * - customer_invoice_receivables is the per-invoice settlement row: settled
 *   (applied allocations) and reserved (planned allocations) are maintained
 *   under its row lock and bounded by CHECK constraints, so an invoice can
 *   never be over-allocated. Reconciliation tests compare it with the ledger.
 * - customer_allocations are never deleted: a release stamps the row.
 * - There is no general ledger in the ERP yet: ledger rows carry a
 *   gl_status ('pending') for the future journal integration (ADR-060).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_receivable_accounts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cra_org')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cra_customer')->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->timestamps();

            $table->unique('customer_id', 'uq_cra_customer');
        });

        Schema::create('customer_receivable_entries', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cre_org')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_cre_branch')->restrictOnDelete();
            $table->foreignId('receivable_account_id')->constrained('customer_receivable_accounts', 'id', 'fk_cre_account')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cre_customer')->restrictOnDelete();
            $table->string('entry_type', 30);
            $table->string('direction', 6);
            $table->decimal('amount', 19, 4);
            $table->char('currency_code', 3);
            $table->date('entry_date');
            $table->date('posting_date');
            $table->date('due_date')->nullable();
            $table->string('number', 60)->nullable()->comment('Transaction number of the source document');
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_cre_rep')->restrictOnDelete();
            $table->foreignId('reverses_entry_id')->nullable()->constrained('customer_receivable_entries', 'id', 'fk_cre_reverses')->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->string('gl_status', 20)->default('pending');
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_cre_posted_by')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'source_type', 'source_id', 'entry_type'], 'uq_cre_source');
            $table->unique('reverses_entry_id', 'uq_cre_reverses');
            $table->index(['receivable_account_id', 'posting_date', 'id'], 'idx_cre_account_date');
            $table->index(['organization_id', 'branch_id', 'posting_date'], 'idx_cre_org_branch_date');
        });
        DB::statement("ALTER TABLE customer_receivable_entries ADD CONSTRAINT chk_cre_amount CHECK (amount > 0 AND direction IN ('debit','credit'))");

        Schema::create('customer_invoice_receivables', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cir_org')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_cir_branch')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cir_customer')->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices', 'id', 'fk_cir_invoice')->restrictOnDelete();
            $table->foreignId('entry_id')->constrained('customer_receivable_entries', 'id', 'fk_cir_entry')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_cir_rep')->restrictOnDelete();
            $table->string('number', 40);
            $table->char('currency_code', 3);
            $table->date('invoice_date');
            $table->date('due_date');
            $table->decimal('total', 19, 4);
            $table->decimal('settled_amount', 19, 4)->default(0);
            $table->decimal('reserved_amount', 19, 4)->default(0);
            $table->boolean('is_disputed')->default(false);
            $table->string('dispute_reason', 500)->nullable();
            $table->timestamps();

            $table->unique('sales_invoice_id', 'uq_cir_invoice');
            $table->index(['organization_id', 'customer_id', 'due_date'], 'idx_cir_org_customer_due');
        });
        DB::statement('ALTER TABLE customer_invoice_receivables ADD CONSTRAINT chk_cir_amounts CHECK (total > 0 AND settled_amount >= 0 AND reserved_amount >= 0 AND settled_amount + reserved_amount <= total)');

        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cpay_org')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_cpay_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cpay_customer')->restrictOnDelete();
            $table->string('method', 20);
            $table->char('currency_code', 3);
            $table->decimal('amount', 19, 4)->comment('Reported until verified; the verified amount afterwards');
            $table->decimal('reported_amount', 19, 4)->comment('As first recorded, never changed');
            $table->decimal('allocated_amount', 19, 4)->default(0);
            $table->date('collection_date');
            $table->foreignId('collected_by_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_cpay_rep')->restrictOnDelete();
            $table->string('reference', 100)->nullable();
            $table->string('bank_name', 100)->nullable();
            $table->string('account_last4', 4)->nullable()->comment('Masked bank account reference');
            $table->date('transfer_date')->nullable();
            $table->foreignId('slip_file_id')->nullable()->constrained('file_records', 'id', 'fk_cpay_slip')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('ledger_entry_id')->nullable()->constrained('customer_receivable_entries', 'id', 'fk_cpay_entry')->restrictOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('customer_receivable_entries', 'id', 'fk_cpay_rev_entry')->restrictOnDelete();
            $table->string('duplicate_key', 220)->virtualAs(
                "CASE WHEN method = 'bank_transfer' AND reference IS NOT NULL AND status NOT IN ('rejected','reversed') THEN LOWER(CONCAT(IFNULL(bank_name,''),'|',reference)) END"
            )->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_cpay_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_cpay_submitted_by')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users', 'id', 'fk_cpay_verified_by')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users', 'id', 'fk_cpay_rejected_by')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_cpay_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_cpay_org_number');
            $table->unique(['organization_id', 'duplicate_key'], 'uq_cpay_duplicate');
            $table->index(['organization_id', 'status', 'collection_date'], 'idx_cpay_org_status_date');
            $table->index(['organization_id', 'customer_id', 'collection_date'], 'idx_cpay_org_customer_date');
        });
        DB::statement('ALTER TABLE customer_payments ADD CONSTRAINT chk_cpay_amounts CHECK (amount > 0 AND reported_amount > 0 AND allocated_amount >= 0 AND allocated_amount <= amount)');

        Schema::create('customer_payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_payment_id')->constrained('customer_payments', 'id', 'fk_cpe_payment')->restrictOnDelete();
            $table->string('event', 40);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'fk_cpe_user')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['customer_payment_id', 'id'], 'idx_cpe_payment');
        });

        Schema::create('customer_cheques', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cchq_org')->restrictOnDelete();
            $table->foreignId('customer_payment_id')->constrained('customer_payments', 'id', 'fk_cchq_payment')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cchq_customer')->restrictOnDelete();
            $table->string('cheque_number', 30);
            $table->string('bank_name', 100);
            $table->string('bank_branch', 100)->nullable();
            $table->date('cheque_date');
            $table->date('received_date');
            $table->decimal('amount', 19, 4);
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->string('deposit_account', 100)->nullable();
            $table->string('deposit_reference', 100)->nullable();
            $table->date('deposited_on')->nullable();
            $table->date('cleared_on')->nullable();
            $table->date('dishonoured_on')->nullable();
            $table->string('active_key', 200)->virtualAs(
                "CASE WHEN status NOT IN ('cancelled','dishonoured','reversed') THEN LOWER(CONCAT(bank_name,'|',cheque_number)) END"
            )->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'fk_cchq_updated_by')->nullOnDelete();
            $table->timestamps();

            $table->unique('customer_payment_id', 'uq_cchq_payment');
            $table->unique(['organization_id', 'active_key'], 'uq_cchq_active');
            $table->index(['organization_id', 'status', 'cheque_date'], 'idx_cchq_org_status_date');
        });

        Schema::create('customer_credit_postings', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_ccp_org')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_ccp_branch')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_ccp_customer')->restrictOnDelete();
            $table->foreignId('customer_credit_note_id')->constrained('customer_credit_notes', 'id', 'fk_ccp_note')->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices', 'id', 'fk_ccp_invoice')->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->decimal('amount', 19, 4);
            $table->decimal('allocated_amount', 19, 4)->default(0);
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('ledger_entry_id')->constrained('customer_receivable_entries', 'id', 'fk_ccp_entry')->restrictOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('customer_receivable_entries', 'id', 'fk_ccp_rev_entry')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_ccp_posted_by')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_ccp_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique('customer_credit_note_id', 'uq_ccp_note');
            $table->index(['organization_id', 'customer_id', 'status'], 'idx_ccp_org_customer');
        });
        DB::statement('ALTER TABLE customer_credit_postings ADD CONSTRAINT chk_ccp_amounts CHECK (amount > 0 AND allocated_amount >= 0 AND allocated_amount <= amount)');

        Schema::create('customer_allocations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cal_org')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cal_customer')->restrictOnDelete();
            $table->foreignId('customer_payment_id')->nullable()->constrained('customer_payments', 'id', 'fk_cal_payment')->restrictOnDelete();
            $table->foreignId('customer_credit_posting_id')->nullable()->constrained('customer_credit_postings', 'id', 'fk_cal_posting')->restrictOnDelete();
            $table->foreignId('invoice_receivable_id')->constrained('customer_invoice_receivables', 'id', 'fk_cal_invoice')->restrictOnDelete();
            $table->decimal('amount', 19, 4);
            $table->string('status', 10);
            $table->foreignId('allocated_by')->nullable()->constrained('users', 'id', 'fk_cal_allocated_by')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users', 'id', 'fk_cal_released_by')->nullOnDelete();
            $table->string('release_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['invoice_receivable_id', 'status'], 'idx_cal_invoice_status');
            $table->index(['customer_payment_id', 'status'], 'idx_cal_payment_status');
            $table->index(['customer_credit_posting_id', 'status'], 'idx_cal_posting_status');
        });
        DB::statement('ALTER TABLE customer_allocations ADD CONSTRAINT chk_cal_amount CHECK (amount > 0 AND ((customer_payment_id IS NULL) <> (customer_credit_posting_id IS NULL)))');

        Schema::create('customer_adjustments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cadj_org')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_cadj_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cadj_customer')->restrictOnDelete();
            $table->string('adjustment_type', 20);
            $table->char('currency_code', 3);
            $table->decimal('amount', 19, 4);
            $table->date('adjustment_date');
            $table->string('reason', 500);
            $table->foreignId('document_file_id')->nullable()->constrained('file_records', 'id', 'fk_cadj_file')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('ledger_entry_id')->nullable()->constrained('customer_receivable_entries', 'id', 'fk_cadj_entry')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_cadj_created_by')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_cadj_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_cadj_org_number');
            $table->index(['organization_id', 'status', 'adjustment_date'], 'idx_cadj_org_status_date');
        });
        DB::statement('ALTER TABLE customer_adjustments ADD CONSTRAINT chk_cadj_amount CHECK (amount > 0)');

        Schema::create('customer_collection_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_ccd_org')->restrictOnDelete();
            $table->foreignId('customer_payment_id')->constrained('customer_payments', 'id', 'fk_ccd_payment')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_ccd_rep')->restrictOnDelete();
            $table->decimal('reported_amount', 19, 4);
            $table->decimal('received_amount', 19, 4);
            $table->decimal('difference', 19, 4)->comment('received - reported (negative = short)');
            $table->string('status', 20);
            $table->string('resolution', 500)->nullable();
            $table->foreignId('raised_by')->nullable()->constrained('users', 'id', 'fk_ccd_raised_by')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users', 'id', 'fk_ccd_resolved_by')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique('customer_payment_id', 'uq_ccd_payment');
            $table->index(['organization_id', 'status'], 'idx_ccd_org_status');
        });

        Schema::create('customer_receipt_prints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_payment_id')->constrained('customer_payments', 'id', 'fk_crp_payment')->restrictOnDelete();
            $table->unsignedInteger('copy_no');
            $table->foreignId('printed_by')->nullable()->constrained('users', 'id', 'fk_crp_user')->nullOnDelete();
            $table->timestamp('printed_at')->useCurrent();

            $table->unique(['customer_payment_id', 'copy_no'], 'uq_crp_payment_copy');
        });

        if (config('erp.audit.db_triggers')) {
            DB::unprepared("CREATE TRIGGER trg_customer_receivable_entries_no_update BEFORE UPDATE ON customer_receivable_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_receivable_entries is append-only'");
            DB::unprepared("CREATE TRIGGER trg_customer_receivable_entries_no_delete BEFORE DELETE ON customer_receivable_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'customer_receivable_entries is append-only'");
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS trg_customer_receivable_entries_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS trg_customer_receivable_entries_no_delete');
        foreach ([
            'customer_receipt_prints', 'customer_collection_discrepancies', 'customer_adjustments', 'customer_allocations',
            'customer_credit_postings', 'customer_cheques', 'customer_payment_events', 'customer_payments',
            'customer_invoice_receivables', 'customer_receivable_entries', 'customer_receivable_accounts',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
