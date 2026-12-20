<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.7 customer returns. A return is raised against an ISSUED sales invoice
 * and holds the returned quantity on the invoice, dispatch and order lines so a
 * line can never be returned (or credited) twice. Stock only moves when the
 * dispositions are posted through StockLedger::post(); this schema stores
 * documents and quantities, never stock balances.
 *
 * Credit notes are operational documents: financial_posting_status stays
 * 'pending_ar_integration' until Stage 2.8 binds the receivables contract.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_return_reasons', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_crr_organization')->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_crr_org_code');
        });

        Schema::create('customer_returns', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_cr_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_cr_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_cr_customer')->restrictOnDelete();
            $table->string('customer_code', 40);
            $table->string('customer_name', 200);
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices', 'id', 'fk_cr_invoice')->restrictOnDelete();
            $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'fk_cr_order')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_cr_warehouse')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_cr_rep')->nullOnDelete();
            $table->date('return_date');
            $table->string('currency_code', 3);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_cr_created_by')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_cr_approved_by')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users', 'id', 'fk_cr_received_by')->nullOnDelete();
            $table->foreignId('inspected_by')->nullable()->constrained('users', 'id', 'fk_cr_inspected_by')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users', 'id', 'fk_cr_completed_by')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'fk_cr_cancelled_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_cr_submitted_by')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('inspected_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('stock_posting_id')->nullable()->constrained('stock_postings', 'id', 'fk_cr_posting')->restrictOnDelete();
            $table->foreignId('stock_adjustment_id')->nullable()->constrained('stock_adjustments', 'id', 'fk_cr_adjustment')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_cr_org_number');
            $table->index(['organization_id', 'status', 'return_date'], 'idx_cr_org_status_date');
            $table->index(['sales_invoice_id', 'status'], 'idx_cr_invoice_status');
            $table->index(['customer_id', 'status'], 'idx_cr_customer_status');
            $table->index(['warehouse_id', 'status'], 'idx_cr_warehouse_status');
        });

        Schema::create('customer_return_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('customer_return_id')->constrained('customer_returns', 'id', 'fk_cri_return')->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('sales_invoice_item_id')->constrained('sales_invoice_items', 'id', 'fk_cri_invoice_item')->restrictOnDelete();
            $table->foreignId('sales_dispatch_item_id')->constrained('sales_dispatch_items', 'id', 'fk_cri_dispatch_item')->restrictOnDelete();
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items', 'id', 'fk_cri_order_item')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_cri_product')->restrictOnDelete();
            $table->foreignId('reason_id')->constrained('customer_return_reasons', 'id', 'fk_cri_reason')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 500);
            $table->string('unit_code', 20);
            $table->decimal('quantity_requested', 19, 4);
            $table->decimal('quantity_received', 19, 4)->default(0);
            $table->decimal('quantity_rejected', 19, 4)->default(0);
            $table->decimal('quantity_credited', 19, 4)->default(0);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->string('condition_notes', 500)->nullable();
            $table->string('inspection_notes', 500)->nullable();
            $table->boolean('warranty_claim')->default(false);
            $table->string('supplier_return_reference', 100)->nullable();
            $table->timestamps();

            $table->unique(['customer_return_id', 'line_no'], 'uq_cri_return_line');
            $table->index('sales_invoice_item_id', 'idx_cri_invoice_item');
            $table->index('product_id', 'idx_cri_product');
        });

        Schema::create('customer_return_dispositions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('customer_return_item_id')->constrained('customer_return_items', 'id', 'fk_crd_item')->cascadeOnDelete();
            $table->string('disposition', 20);
            $table->decimal('quantity', 19, 4);
            $table->foreignId('warehouse_location_id')->nullable()->constrained('warehouse_locations', 'id', 'fk_crd_location')->restrictOnDelete();
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->decimal('total_value', 19, 4)->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements', 'id', 'fk_crd_movement')->restrictOnDelete();
            $table->timestamps();

            $table->index(['customer_return_item_id', 'disposition'], 'idx_crd_item_disposition');
        });

        Schema::create('customer_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_ccn_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_ccn_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('customer_return_id')->constrained('customer_returns', 'id', 'fk_ccn_return')->restrictOnDelete();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices', 'id', 'fk_ccn_invoice')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_ccn_customer')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_ccn_rep')->nullOnDelete();
            $table->string('customer_code', 40);
            $table->string('customer_name', 200);
            $table->date('credit_date');
            $table->string('currency_code', 3);
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->string('financial_posting_status', 30)->default('pending_ar_integration');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_ccn_created_by')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users', 'id', 'fk_ccn_issued_by')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'fk_ccn_cancelled_by')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_ccn_org_number');
            $table->index(['organization_id', 'status', 'credit_date'], 'idx_ccn_org_status_date');
            $table->index(['customer_return_id', 'status'], 'idx_ccn_return_status');
        });

        Schema::create('customer_credit_note_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('customer_credit_note_id')->constrained('customer_credit_notes', 'id', 'fk_ccni_note')->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('customer_return_item_id')->constrained('customer_return_items', 'id', 'fk_ccni_return_item')->restrictOnDelete();
            $table->foreignId('sales_invoice_item_id')->constrained('sales_invoice_items', 'id', 'fk_ccni_invoice_item')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_ccni_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 500);
            $table->string('unit_code', 20);
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->json('tax_snapshot')->nullable();
            $table->decimal('line_total', 19, 4);
            $table->timestamps();

            $table->unique(['customer_credit_note_id', 'line_no'], 'uq_ccni_note_line');
        });

        // Database-level guards: whatever the application does, quantities cannot go out of range.
        DB::statement('ALTER TABLE customer_return_items ADD CONSTRAINT chk_cri_quantities CHECK (quantity_requested > 0 AND quantity_received >= 0 AND quantity_rejected >= 0 AND quantity_credited >= 0 AND quantity_received <= quantity_requested AND quantity_rejected <= quantity_received AND quantity_credited <= quantity_received - quantity_rejected)');
        DB::statement('ALTER TABLE customer_return_dispositions ADD CONSTRAINT chk_crd_quantity CHECK (quantity > 0)');
        DB::statement('ALTER TABLE customer_credit_note_items ADD CONSTRAINT chk_ccni_quantity CHECK (quantity > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credit_note_items');
        Schema::dropIfExists('customer_credit_notes');
        Schema::dropIfExists('customer_return_dispositions');
        Schema::dropIfExists('customer_return_items');
        Schema::dropIfExists('customer_returns');
        Schema::dropIfExists('customer_return_reasons');
    }
};
