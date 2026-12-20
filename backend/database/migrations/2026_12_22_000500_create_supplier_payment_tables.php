<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing part 4: supplier payments, their allocations to invoices, and
 * supplier credit notes.
 *
 * - supplier_payments.allocated_amount is the part of the payment promised or
 *   applied to invoices; CHECK keeps it within the amount, so a payment can
 *   never fund more than it holds. The unallocated remainder is an advance.
 * - supplier_payment_allocations are never deleted: a release stamps the row.
 *   status planned = reserved against an unposted payment (counts against the
 *   invoice balance), applied = the payment is posted to the supplier ledger.
 * - Bank details (account, cheque number) are encrypted at rest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_spay_organization')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('supplier_id')->constrained('suppliers', 'id', 'fk_spay_supplier')->restrictOnDelete();
            $table->date('payment_date');
            $table->char('currency_code', 3);
            $table->decimal('amount', 19, 4);
            $table->decimal('allocated_amount', 19, 4)->default(0);
            $table->string('method', 30);
            $table->text('bank_account_reference')->nullable()->comment('Encrypted');
            $table->string('transaction_reference', 100)->nullable();
            $table->text('cheque_number')->nullable()->comment('Encrypted');
            $table->date('cheque_date')->nullable();
            $table->string('cheque_status', 20)->nullable();
            $table->string('cheque_status_reason', 500)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('ledger_entry_id')->nullable()->constrained('supplier_ledger_entries', 'id', 'fk_spay_ledger_entry')->restrictOnDelete();
            $table->foreignId('reversal_ledger_entry_id')->nullable()->constrained('supplier_ledger_entries', 'id', 'fk_spay_reversal_entry')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_spay_created_by')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_spay_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_spay_posted_by')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_spay_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_spay_org_number');
            $table->index(['organization_id', 'status', 'payment_date'], 'idx_spay_org_status_date');
            $table->index(['organization_id', 'supplier_id', 'payment_date'], 'idx_spay_org_supplier_date');
        });
        DB::statement('ALTER TABLE supplier_payments ADD CONSTRAINT chk_spay_amounts CHECK (amount > 0 AND allocated_amount >= 0 AND allocated_amount <= amount)');

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_spal_organization')->restrictOnDelete();
            $table->foreignId('supplier_payment_id')->constrained('supplier_payments', 'id', 'fk_spal_payment')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices', 'id', 'fk_spal_invoice')->restrictOnDelete();
            $table->decimal('amount', 19, 4);
            $table->string('status', 10);
            $table->foreignId('allocated_by')->nullable()->constrained('users', 'id', 'fk_spal_allocated_by')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->string('release_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['supplier_invoice_id', 'status'], 'idx_spal_invoice_status');
            $table->index(['supplier_payment_id', 'status'], 'idx_spal_payment_status');
        });
        DB::statement('ALTER TABLE supplier_payment_allocations ADD CONSTRAINT chk_spal_amount CHECK (amount > 0)');

        Schema::create('supplier_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_scn_organization')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('supplier_id')->constrained('suppliers', 'id', 'fk_scn_supplier')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices', 'id', 'fk_scn_invoice')->restrictOnDelete();
            $table->string('credit_note_number', 100);
            $table->string('credit_note_number_normalized', 100);
            $table->string('reason_type', 30);
            $table->date('credit_date');
            $table->char('currency_code', 3);
            $table->decimal('subtotal', 19, 4);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4);
            $table->decimal('applied_amount', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('ledger_entry_id')->nullable()->constrained('supplier_ledger_entries', 'id', 'fk_scn_ledger_entry')->restrictOnDelete();
            $table->foreignId('reversal_ledger_entry_id')->nullable()->constrained('supplier_ledger_entries', 'id', 'fk_scn_reversal_entry')->restrictOnDelete();
            $table->unsignedBigInteger('active_key_supplier_id')
                ->virtualAs("CASE WHEN status NOT IN ('cancelled','rejected','reversed') THEN supplier_id END")->nullable();
            $table->string('active_key_number', 100)
                ->virtualAs("CASE WHEN status NOT IN ('cancelled','rejected','reversed') THEN credit_note_number_normalized END")->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_scn_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_scn_submitted_by')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_scn_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_scn_posted_by')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_scn_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_scn_org_number');
            $table->unique(['organization_id', 'active_key_supplier_id', 'active_key_number'], 'uq_scn_org_supplier_number');
            $table->index(['organization_id', 'status', 'credit_date'], 'idx_scn_org_status_date');
            $table->index('supplier_invoice_id', 'idx_scn_invoice');
        });
        DB::statement('ALTER TABLE supplier_credit_notes ADD CONSTRAINT chk_scn_amounts CHECK (total >= 0 AND applied_amount >= 0 AND applied_amount <= total)');

        Schema::create('supplier_credit_note_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_credit_note_id')->constrained('supplier_credit_notes', 'id', 'fk_scn_lines_note')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('supplier_invoice_line_id')->nullable()->constrained('supplier_invoice_lines', 'id', 'fk_scn_lines_inv_line')->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('tax_rate', 7, 4)->default(0);
            $table->decimal('subtotal', 19, 4);
            $table->decimal('tax_amount', 19, 4);
            $table->decimal('total', 19, 4);
            $table->timestamps();

            $table->unique(['supplier_credit_note_id', 'line_no'], 'uq_scn_lines_note_line');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_credit_note_lines');
        Schema::dropIfExists('supplier_credit_notes');
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
    }
};
