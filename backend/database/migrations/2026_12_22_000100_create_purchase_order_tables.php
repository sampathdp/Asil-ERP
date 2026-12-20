<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing module, part 1 (Stage 2.3): purchase orders.
 *
 * - purchase_orders: header with the supplier terms snapshot, currency (the
 *   supplier terms currency) and exact decimal totals. Approved orders are not
 *   edited in place: changes go through purchase_order_revisions.
 * - purchase_order_lines: product snapshot (part number, description, unit) and
 *   the running received / invoiced quantities maintained by GRN and invoice posting.
 * - purchase_order_revisions: controlled amendments with before/after snapshots.
 * - purchasing_status_history: append-only history for every purchasing document
 *   (approval history, reasons, actors).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_po_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_po_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('supplier_id')->constrained('suppliers', 'id', 'fk_po_supplier')->restrictOnDelete();
            $table->foreignId('supplier_terms_id')->constrained('supplier_terms', 'id', 'fk_po_supplier_terms')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_po_warehouse')->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()->constrained('warehouse_locations', 'id', 'fk_po_location')->restrictOnDelete();
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->char('currency_code', 3);
            $table->string('supplier_reference', 100)->nullable();
            $table->string('internal_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            $table->unsignedInteger('revision_no')->default(0);
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('discount_total', 19, 4)->default(0);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_po_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_po_submitted_by')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_po_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users', 'id', 'fk_po_rejected_by')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'fk_po_cancelled_by')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users', 'id', 'fk_po_closed_by')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_po_org_number');
            $table->index(['organization_id', 'status', 'order_date'], 'idx_po_org_status_date');
            $table->index(['organization_id', 'supplier_id', 'order_date'], 'idx_po_org_supplier_date');
            $table->index(['organization_id', 'warehouse_id'], 'idx_po_org_warehouse');
        });

        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders', 'id', 'fk_po_lines_order')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_po_lines_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 255);
            $table->foreignId('unit_of_measure_id')->constrained('units_of_measure', 'id', 'fk_po_lines_unit')->restrictOnDelete();
            $table->string('unit_code', 20);
            $table->decimal('quantity_ordered', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('discount_amount', 19, 4)->default(0);
            $table->decimal('tax_rate', 7, 4)->default(0);
            $table->string('tax_reference', 50)->nullable();
            $table->decimal('subtotal', 19, 4);
            $table->decimal('tax_amount', 19, 4);
            $table->decimal('total', 19, 4);
            // Maintained only by GRN posting / invoice posting.
            $table->decimal('quantity_received', 19, 4)->default(0);
            $table->decimal('quantity_rejected', 19, 4)->default(0);
            $table->decimal('quantity_invoiced', 19, 4)->default(0);
            $table->unsignedInteger('revision_no_added')->default(0);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['purchase_order_id', 'line_no'], 'uq_po_lines_order_line');
            $table->index('product_id', 'idx_po_lines_product');
        });
        DB::statement('ALTER TABLE purchase_order_lines ADD CONSTRAINT chk_po_lines_qty CHECK (quantity_ordered > 0 AND unit_price >= 0 AND discount_amount >= 0 AND quantity_received >= 0 AND quantity_rejected >= 0 AND quantity_invoiced >= 0)');

        Schema::create('purchase_order_revisions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_po_rev_organization')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders', 'id', 'fk_po_rev_order')->restrictOnDelete();
            $table->unsignedInteger('revision_no');
            $table->string('status', 20);
            $table->string('reason', 500);
            $table->json('proposed')->comment('Proposed header fields and lines');
            $table->json('before')->nullable()->comment('Order values replaced when approved');
            $table->json('after')->nullable()->comment('Order values after approval');
            $table->foreignId('requested_by')->nullable()->constrained('users', 'id', 'fk_po_rev_requested_by')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->foreignId('decided_by')->nullable()->constrained('users', 'id', 'fk_po_rev_decided_by')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['purchase_order_id', 'revision_no'], 'uq_po_rev_order_no');
            $table->index(['organization_id', 'status'], 'idx_po_rev_org_status');
        });

        Schema::create('purchasing_status_history', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_pur_hist_organization')->restrictOnDelete();
            $table->string('document_type', 30);
            $table->unsignedBigInteger('document_id');
            $table->string('action', 40);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users', 'id', 'fk_pur_hist_actor')->nullOnDelete();
            $table->timestamp('created_at');

            $table->index(['document_type', 'document_id', 'id'], 'idx_pur_hist_document');
            $table->index(['organization_id', 'created_at'], 'idx_pur_hist_org_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchasing_status_history');
        Schema::dropIfExists('purchase_order_revisions');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
    }
};
