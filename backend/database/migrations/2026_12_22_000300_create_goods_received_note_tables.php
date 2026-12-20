<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing part 2: goods received notes. Only a POSTED receipt changes stock
 * (through StockLedger::post()); accepted quantity feeds the purchase order,
 * rejected / damaged quantity is recorded here and never becomes stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_received_notes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_grn_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_grn_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('supplier_id')->constrained('suppliers', 'id', 'fk_grn_supplier')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders', 'id', 'fk_grn_order')->restrictOnDelete();
            $table->unsignedInteger('order_revision_no')->default(0);
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_grn_warehouse')->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()->constrained('warehouse_locations', 'id', 'fk_grn_location')->restrictOnDelete();
            $table->string('delivery_note_reference', 100)->nullable();
            $table->date('received_date');
            $table->foreignId('received_by')->nullable()->constrained('users', 'id', 'fk_grn_received_by')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('stock_posting_id')->nullable()->constrained('stock_postings', 'id', 'fk_grn_posting')->restrictOnDelete();
            $table->foreignId('reversal_posting_id')->nullable()->constrained('stock_postings', 'id', 'fk_grn_reversal_posting')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_grn_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_grn_submitted_by')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_grn_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_grn_posted_by')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'fk_grn_cancelled_by')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_grn_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_grn_org_number');
            $table->index(['organization_id', 'status', 'received_date'], 'idx_grn_org_status_date');
            $table->index(['purchase_order_id', 'status'], 'idx_grn_order_status');
            $table->index(['organization_id', 'supplier_id'], 'idx_grn_org_supplier');
        });

        Schema::create('goods_received_note_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('goods_received_note_id')->constrained('goods_received_notes', 'id', 'fk_grn_lines_grn')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines', 'id', 'fk_grn_lines_po_line')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_grn_lines_product')->restrictOnDelete();
            $table->foreignId('unit_of_measure_id')->constrained('units_of_measure', 'id', 'fk_grn_lines_unit')->restrictOnDelete();
            $table->string('unit_code', 20);
            $table->foreignId('warehouse_location_id')->nullable()->constrained('warehouse_locations', 'id', 'fk_grn_lines_location')->restrictOnDelete();
            // Snapshots at creation / posting.
            $table->decimal('quantity_ordered', 19, 4);
            $table->decimal('quantity_previously_received', 19, 4);
            // What the dock counted, split by inspection outcome.
            $table->decimal('quantity_received', 19, 4);
            $table->decimal('quantity_accepted', 19, 4)->default(0);
            $table->decimal('quantity_rejected', 19, 4)->default(0);
            $table->decimal('quantity_damaged', 19, 4)->default(0);
            $table->decimal('quantity_pending_inspection', 19, 4)->default(0);
            // Purchase cost reference: PO line net unit cost (discount applied, tax excluded) in the order currency.
            $table->decimal('unit_cost', 19, 4)->default(0);
            $table->string('inspection_notes', 500)->nullable();
            $table->string('rejection_disposition', 500)->nullable();
            $table->timestamps();

            $table->unique(['goods_received_note_id', 'line_no'], 'uq_grn_lines_grn_line');
            $table->unique(['goods_received_note_id', 'purchase_order_line_id'], 'uq_grn_lines_grn_po_line');
            $table->index('purchase_order_line_id', 'idx_grn_lines_po_line');
        });
        DB::statement('ALTER TABLE goods_received_note_lines ADD CONSTRAINT chk_grn_lines_qty CHECK (quantity_received > 0 AND quantity_accepted >= 0 AND quantity_rejected >= 0 AND quantity_damaged >= 0 AND quantity_pending_inspection >= 0 AND quantity_accepted + quantity_rejected + quantity_damaged + quantity_pending_inspection = quantity_received)');
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_received_note_lines');
        Schema::dropIfExists('goods_received_notes');
    }
};
