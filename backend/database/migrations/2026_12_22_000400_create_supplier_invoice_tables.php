<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing part 3: supplier invoices (financial documents, separate from
 * orders and receipts) and their three-way matching results.
 *
 * - Duplicate protection: unique (organisation, supplier, normalised invoice
 *   number) over invoices that still count (not cancelled / rejected /
 *   reversed), enforced by a generated column so concurrent requests cannot
 *   both succeed.
 * - amount_settled is the part of the total already paid or credited; a CHECK
 *   keeps it between 0 and the total, so an invoice balance can never go
 *   negative whatever the application does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_sinv_organization')->restrictOnDelete();
            $table->string('internal_reference', 40);
            $table->foreignId('supplier_id')->constrained('suppliers', 'id', 'fk_sinv_supplier')->restrictOnDelete();
            $table->foreignId('supplier_terms_id')->constrained('supplier_terms', 'id', 'fk_sinv_terms')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders', 'id', 'fk_sinv_order')->restrictOnDelete();
            $table->string('invoice_number', 100);
            $table->string('invoice_number_normalized', 100);
            $table->date('invoice_date');
            $table->date('received_date');
            $table->date('due_date');
            $table->char('currency_code', 3);
            $table->decimal('subtotal', 19, 4);
            $table->decimal('discount_total', 19, 4)->default(0);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('other_charges', 19, 4)->default(0);
            $table->decimal('total', 19, 4);
            $table->decimal('amount_settled', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->string('match_status', 30)->default('pending_matching');
            $table->timestamp('matched_at')->nullable();
            $table->string('exception_reason', 500)->nullable();
            $table->foreignId('ledger_entry_id')->nullable()->constrained('supplier_ledger_entries', 'id', 'fk_sinv_ledger_entry')->restrictOnDelete();
            $table->foreignId('reversal_ledger_entry_id')->nullable()->constrained('supplier_ledger_entries', 'id', 'fk_sinv_reversal_entry')->restrictOnDelete();
            $table->unsignedBigInteger('active_key_supplier_id')
                ->virtualAs("CASE WHEN status NOT IN ('cancelled','rejected','reversed') THEN supplier_id END")->nullable();
            $table->string('active_key_number', 100)
                ->virtualAs("CASE WHEN status NOT IN ('cancelled','rejected','reversed') THEN invoice_number_normalized END")->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_sinv_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_sinv_submitted_by')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_sinv_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_sinv_posted_by')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_sinv_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'internal_reference'], 'uq_sinv_org_reference');
            $table->unique(['organization_id', 'active_key_supplier_id', 'active_key_number'], 'uq_sinv_org_supplier_number');
            $table->index(['organization_id', 'status', 'due_date'], 'idx_sinv_org_status_due');
            $table->index(['organization_id', 'supplier_id', 'invoice_date'], 'idx_sinv_org_supplier_date');
            $table->index('purchase_order_id', 'idx_sinv_order');
        });
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT chk_sinv_amounts CHECK (total >= 0 AND amount_settled >= 0 AND amount_settled <= total AND other_charges >= 0 AND subtotal >= 0)');

        Schema::create('supplier_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices', 'id', 'fk_sinv_lines_invoice')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('purchase_order_line_id')->nullable()->constrained('purchase_order_lines', 'id', 'fk_sinv_lines_po_line')->restrictOnDelete();
            $table->foreignId('goods_received_note_line_id')->nullable()->constrained('goods_received_note_lines', 'id', 'fk_sinv_lines_grn_line')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products', 'id', 'fk_sinv_lines_product')->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('discount_amount', 19, 4)->default(0);
            $table->decimal('tax_rate', 7, 4)->default(0);
            $table->decimal('subtotal', 19, 4);
            $table->decimal('tax_amount', 19, 4);
            $table->decimal('total', 19, 4);
            $table->timestamps();

            $table->unique(['supplier_invoice_id', 'line_no'], 'uq_sinv_lines_invoice_line');
            $table->index('purchase_order_line_id', 'idx_sinv_lines_po_line');
            $table->index('goods_received_note_line_id', 'idx_sinv_lines_grn_line');
        });

        Schema::create('supplier_invoice_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices', 'id', 'fk_sinv_rcpt_invoice')->restrictOnDelete();
            $table->foreignId('goods_received_note_id')->constrained('goods_received_notes', 'id', 'fk_sinv_rcpt_grn')->restrictOnDelete();
            $table->unique(['supplier_invoice_id', 'goods_received_note_id'], 'uq_sinv_rcpt');
        });

        Schema::create('supplier_invoice_matches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices', 'id', 'fk_sinv_match_invoice')->cascadeOnDelete();
            $table->foreignId('supplier_invoice_line_id')->nullable()->constrained('supplier_invoice_lines', 'id', 'fk_sinv_match_line')->cascadeOnDelete();
            $table->string('check_code', 40);
            $table->string('message', 500);
            $table->string('expected', 60)->nullable();
            $table->string('actual', 60)->nullable();
            $table->timestamp('created_at');

            $table->index(['supplier_invoice_id', 'check_code'], 'idx_sinv_match_invoice_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_matches');
        Schema::dropIfExists('supplier_invoice_receipts');
        Schema::dropIfExists('supplier_invoice_lines');
        Schema::dropIfExists('supplier_invoices');
    }
};
