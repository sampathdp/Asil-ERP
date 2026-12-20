<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.6: quotations. A quotation never moves or reserves stock; its price
 * snapshots are copied unchanged onto the order it converts into.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_quotations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_sq_organization')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_sq_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('customer_id')->constrained('customers', 'id', 'fk_sq_customer')->restrictOnDelete();
            $table->string('customer_code', 40);
            $table->string('customer_name', 200);
            $table->string('delivery_address', 500)->nullable();
            $table->foreignId('sales_representative_id')->nullable()->constrained('sales_representatives', 'id', 'fk_sq_rep')->restrictOnDelete();
            $table->string('sales_channel', 20);
            $table->string('payment_terms', 20);
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_sq_warehouse')->restrictOnDelete();
            $table->date('quotation_date');
            $table->date('valid_until');
            $table->string('currency_code', 3);
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('tax_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4)->default(0);
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->unsignedInteger('revision_no')->default(0);
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders', 'id', 'fk_sq_order')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'fk_sq_created_by')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'fk_sq_submitted_by')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'fk_sq_approved_by')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_sq_org_number');
            $table->unique('sales_order_id', 'uq_sq_order');
            $table->index(['organization_id', 'status', 'valid_until'], 'idx_sq_org_status_valid');
            $table->index(['organization_id', 'customer_id'], 'idx_sq_org_customer');
        });

        Schema::create('sales_quotation_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_quotation_id')->constrained('sales_quotations', 'id', 'fk_sqi_quotation')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_sqi_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 500);
            $table->foreignId('unit_of_measure_id')->constrained('units_of_measure', 'id', 'fk_sqi_unit')->restrictOnDelete();
            $table->string('unit_code', 20);
            $table->string('price_type', 30);
            $table->decimal('list_price', 19, 4);
            $table->decimal('unit_price', 19, 4);
            $table->string('override_reason', 500)->nullable();
            $table->foreignId('override_by')->nullable()->constrained('users', 'id', 'fk_sqi_override_by')->nullOnDelete();
            $table->json('tax_snapshot')->nullable();
            $table->decimal('quantity_requested', 19, 4);
            $table->decimal('line_total', 19, 4);
            $table->timestamps();

            $table->unique(['sales_quotation_id', 'line_no'], 'uq_sqi_quotation_line');
        });

        Schema::create('sales_quotation_revisions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('sales_quotation_id')->constrained('sales_quotations', 'id', 'fk_sqr_quotation')->restrictOnDelete();
            $table->unsignedInteger('revision_no');
            $table->string('reason', 500);
            $table->json('snapshot');
            $table->foreignId('revised_by')->nullable()->constrained('users', 'id', 'fk_sqr_revised_by')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['sales_quotation_id', 'revision_no'], 'uq_sqr_quotation_revision');
        });

        DB::statement('ALTER TABLE sales_quotation_items ADD CONSTRAINT chk_sqi_quantity CHECK (quantity_requested > 0)');
        // The order created from a quotation points back at it (unique: one order per quotation).
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->foreign('quotation_id', 'fk_so_quotation')->references('id')->on('sales_quotations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', fn (Blueprint $t) => $t->dropForeign('fk_so_quotation'));
        Schema::dropIfExists('sales_quotation_revisions');
        Schema::dropIfExists('sales_quotation_items');
        Schema::dropIfExists('sales_quotations');
    }
};
