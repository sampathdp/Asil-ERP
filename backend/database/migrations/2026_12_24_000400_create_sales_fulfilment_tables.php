<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.6 part 2: picking, dispatch and invoicing. Only a POSTED dispatch
 * moves stock (StockLedger::post). Invoices bill dispatched quantities; their
 * financial posting is a Stage 2.8 contract (financial_posting_status).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_picks', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_pick_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_pick_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'fk_pick_order')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_pick_warehouse')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_pick_rep')->restrictOnDelete();
            $table->string('status', 20);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_pick_created_by')->nullOnDelete();
            $table->foreignId('picked_by')->nullable()->constrained('users', 'id', 'fk_pick_picked_by')->nullOnDelete();
            $table->timestamp('picked_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_pick_org_number');
            $table->index(['sales_order_id', 'status'], 'idx_pick_order_status');
            $table->index(['warehouse_id', 'status'], 'idx_pick_warehouse_status');
        });

        Schema::create('sales_pick_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_pick_id')->constrained('sales_picks', 'id', 'fk_pick_items_pick')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items', 'id', 'fk_pick_items_order_item')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_pick_items_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 500);
            $table->string('unit_code', 20);
            // Where the stock is, at the time the list was made (bin / rack / shelf code).
            $table->foreignId('warehouse_location_id')->nullable()->constrained('warehouse_locations', 'id', 'fk_pick_items_location')->restrictOnDelete();
            $table->decimal('quantity_requested', 19, 4);
            $table->decimal('quantity_reserved', 19, 4);
            $table->decimal('quantity_to_pick', 19, 4);
            $table->decimal('quantity_picked', 19, 4)->default(0);
            $table->decimal('quantity_short', 19, 4)->default(0);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['sales_pick_id', 'line_no'], 'uq_pick_items_pick_line');
        });

        Schema::create('sales_dispatches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_dsp_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_dsp_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'fk_dsp_order')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_dsp_customer')->restrictOnDelete();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_dsp_rep')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_dsp_warehouse')->restrictOnDelete();
            $table->date('dispatch_date');
            $table->string('transport_method', 100)->nullable();
            $table->string('vehicle_number', 50)->nullable();
            $table->string('driver_name', 150)->nullable();
            $table->string('delivery_address', 500)->nullable();
            $table->string('delivery_reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('stock_posting_id')->nullable()->constrained('stock_postings', 'id', 'fk_dsp_posting')->restrictOnDelete();
            $table->foreignId('reversal_posting_id')->nullable()->constrained('stock_postings', 'id', 'fk_dsp_reversal_posting')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_dsp_created_by')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'fk_dsp_posted_by')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'fk_dsp_reversed_by')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_dsp_org_number');
            $table->index(['sales_order_id', 'status'], 'idx_dsp_order_status');
            $table->index(['organization_id', 'status', 'dispatch_date'], 'idx_dsp_org_status_date');
        });

        Schema::create('sales_dispatch_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_dispatch_id')->constrained('sales_dispatches', 'id', 'fk_dsp_items_dispatch')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items', 'id', 'fk_dsp_items_order_item')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_dsp_items_product')->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()->constrained('warehouse_locations', 'id', 'fk_dsp_items_location')->restrictOnDelete();
            $table->decimal('quantity', 19, 4);
            // Cost basis recorded by the stock ledger when the dispatch is posted (read from the movement; used to value customer returns).
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements', 'id', 'fk_dsp_items_movement')->restrictOnDelete();
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->decimal('total_cost', 19, 4)->nullable();
            $table->decimal('quantity_invoiced', 19, 4)->default(0);
            $table->decimal('quantity_returned', 19, 4)->default(0);
            $table->timestamps();

            $table->unique(['sales_dispatch_id', 'line_no'], 'uq_dsp_items_dispatch_line');
            $table->index('sales_order_item_id', 'idx_dsp_items_order_item');
        });

        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_inv_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_inv_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'fk_inv_order')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_inv_customer')->restrictOnDelete();
            $table->string('customer_code', 40);
            $table->string('customer_name', 200);
            $table->string('billing_address', 500)->nullable();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_inv_rep')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_inv_warehouse')->restrictOnDelete();
            $table->string('payment_terms', 20);
            $table->unsignedInteger('credit_period_days')->default(0);
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->string('currency_code', 3);
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            // pending_ar_integration until Stage 2.8 binds the receivables contract; never faked.
            $table->string('financial_posting_status', 30)->default('pending_ar_integration');
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_inv_created_by')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users', 'id', 'fk_inv_issued_by')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'fk_inv_cancelled_by')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_inv_org_number');
            $table->index(['sales_order_id', 'status'], 'idx_inv_order_status');
            $table->index(['organization_id', 'customer_id', 'invoice_date'], 'idx_inv_org_customer_date');
            $table->index(['organization_id', 'status', 'invoice_date'], 'idx_inv_org_status_date');
        });

        Schema::create('sales_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices', 'id', 'fk_inv_items_invoice')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('sales_dispatch_item_id')->constrained('sales_dispatch_items', 'id', 'fk_inv_items_dispatch_item')->restrictOnDelete();
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items', 'id', 'fk_inv_items_order_item')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_inv_items_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 500);
            $table->string('unit_code', 20);
            $table->decimal('quantity', 19, 4);
            $table->decimal('list_price', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->json('tax_snapshot')->nullable();
            $table->decimal('line_total', 19, 4);
            // Accepted customer returns credited against this line (Stage 2.7).
            $table->decimal('quantity_returned', 19, 4)->default(0);
            $table->timestamps();

            $table->unique(['sales_invoice_id', 'line_no'], 'uq_inv_items_invoice_line');
            $table->index('sales_dispatch_item_id', 'idx_inv_items_dispatch_item');
        });

        DB::statement('ALTER TABLE sales_pick_items ADD CONSTRAINT chk_pick_items_quantities CHECK (quantity_to_pick >= 0 AND quantity_picked >= 0 AND quantity_short >= 0 AND quantity_picked + quantity_short <= quantity_to_pick)');
        DB::statement('ALTER TABLE sales_dispatch_items ADD CONSTRAINT chk_dsp_items_quantities CHECK (quantity > 0 AND quantity_invoiced >= 0 AND quantity_invoiced <= quantity AND quantity_returned >= 0 AND quantity_returned <= quantity)');
        DB::statement('ALTER TABLE sales_invoice_items ADD CONSTRAINT chk_inv_items_quantities CHECK (quantity > 0 AND quantity_returned >= 0 AND quantity_returned <= quantity)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoices');
        Schema::dropIfExists('sales_dispatch_items');
        Schema::dropIfExists('sales_dispatches');
        Schema::dropIfExists('sales_pick_items');
        Schema::dropIfExists('sales_picks');
    }
};
