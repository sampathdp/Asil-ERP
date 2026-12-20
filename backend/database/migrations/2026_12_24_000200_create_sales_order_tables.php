<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.6 part 1: sales orders. Prices, customer and representative are
 * snapshots; stock is only earmarked (stock_reservations), never moved here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_so_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_so_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_so_customer')->restrictOnDelete();
            $table->string('customer_code', 40);
            $table->string('customer_name', 200);
            $table->string('delivery_address', 500)->nullable();
            // Representative snapshot: later customer reassignment never changes it.
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_so_rep')->restrictOnDelete();
            $table->string('sales_channel', 20);
            $table->string('payment_terms', 20);
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_so_warehouse')->restrictOnDelete();
            $table->date('order_date');
            $table->date('required_date')->nullable();
            $table->string('customer_reference', 100)->nullable();
            $table->string('currency_code', 3);
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            $table->unsignedInteger('revision_no')->default(0);
            // Credit control: what could be verified when the order was submitted.
            $table->string('credit_check', 30)->default('not_required');
            $table->string('credit_override_reason', 500)->nullable();
            $table->foreignId('credit_override_by')->nullable()->constrained('users', 'id', 'fk_so_credit_override_by')->nullOnDelete();
            $table->foreignId('quotation_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_so_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_so_submitted_by')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_so_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users', 'id', 'fk_so_cancelled_by')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_so_org_number');
            $table->unique(['organization_id', 'quotation_id'], 'uq_so_org_quotation');
            $table->index(['organization_id', 'status', 'order_date'], 'idx_so_org_status_date');
            $table->index(['organization_id', 'customer_id'], 'idx_so_org_customer');
            $table->index(['organization_id', 'sales_representative_id'], 'idx_so_org_rep');
            $table->index(['warehouse_id', 'status'], 'idx_so_warehouse_status');
        });

        Schema::create('sales_order_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'fk_soi_order')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_soi_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 500);
            $table->foreignId('unit_of_measure_id')->constrained('units_of_measure', 'id', 'fk_soi_unit')->restrictOnDelete();
            $table->string('unit_code', 20);
            $table->string('price_type', 30);
            $table->decimal('list_price', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->string('override_reason', 500)->nullable();
            $table->foreignId('override_by')->nullable()->constrained('users', 'id', 'fk_soi_override_by')->nullOnDelete();
            $table->json('tax_snapshot')->nullable();
            $table->decimal('quantity_requested', 19, 4);
            $table->decimal('quantity_approved', 19, 4)->default(0);
            $table->decimal('quantity_reserved', 19, 4)->default(0);
            $table->decimal('quantity_dispatched', 19, 4)->default(0);
            $table->decimal('quantity_invoiced', 19, 4)->default(0);
            $table->decimal('quantity_returned', 19, 4)->default(0);
            $table->decimal('line_total', 19, 4);
            $table->timestamps();

            $table->unique(['sales_order_id', 'line_no'], 'uq_soi_order_line');
            $table->index('product_id', 'idx_soi_product');
        });

        Schema::create('sales_status_history', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_ssh_organization')->restrictOnDelete();
            $table->string('document_type', 40);
            $table->unsignedBigInteger('document_id');
            $table->string('action', 40);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users', 'id', 'fk_ssh_actor')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'document_type', 'document_id'], 'idx_ssh_document');
        });

        Schema::create('sales_order_revisions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_order_id')->constrained('sales_orders', 'id', 'fk_sor_order')->restrictOnDelete();
            $table->unsignedInteger('revision_no');
            $table->string('reason', 500);
            $table->json('before_snapshot');
            $table->json('after_snapshot');
            $table->foreignId('revised_by')->nullable()->constrained('users', 'id', 'fk_sor_revised_by')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['sales_order_id', 'revision_no'], 'uq_sor_order_revision');
        });

        DB::statement('ALTER TABLE sales_order_items ADD CONSTRAINT chk_soi_quantities CHECK (quantity_requested >= 0 AND quantity_reserved >= 0 AND quantity_dispatched >= 0 AND quantity_invoiced >= 0 AND quantity_returned >= 0 AND quantity_invoiced <= quantity_dispatched AND quantity_dispatched <= quantity_approved AND quantity_approved <= quantity_requested)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_revisions');
        Schema::dropIfExists('sales_status_history');
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
    }
};
