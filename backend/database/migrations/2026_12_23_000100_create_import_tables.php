<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.4 imports: shipments, items, exchange rates, cost categories and
 * costs, landed-cost calculations and their append-only postings.
 *
 * Money is decimal(19,4); exchange rates decimal(19,8) (base units per one
 * foreign unit). Purchasing documents are linked, never copied: the shipment
 * stores only snapshots it needs to stay reproducible (rate, price, part).
 */
return new class extends Migration
{
    private function user(Blueprint $table, string $column, string $fk): void
    {
        $table->foreignId($column)->nullable()->constrained('users', 'id', $fk)->nullOnDelete();
    }

    public function up(): void
    {
        Schema::create('import_exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_rates_org')->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->char('base_currency_code', 3);
            $table->decimal('rate', 19, 8);
            $table->date('effective_date');
            // What the rate is meant for: a rate is never silently reused for another purpose.
            $table->string('rate_type', 30);
            $table->string('source', 100);
            $table->string('reference', 150)->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $this->user($table, 'created_by', 'fk_imp_rates_created_by');
            $this->user($table, 'approved_by', 'fk_imp_rates_approved_by');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'currency_code', 'rate_type', 'effective_date'], 'idx_imp_rates_lookup');
            $table->index(['organization_id', 'status'], 'idx_imp_rates_status');
        });

        Schema::create('import_cost_categories', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_cat_org')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            // freight, customs, insurance, handling, other: drives the landed-cost breakdown column.
            $table->string('cost_group', 20);
            // capitalized, non_recoverable_tax, recoverable_tax, expense, financial.
            $table->string('capitalization_class', 30);
            $table->string('default_allocation_method', 20);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_imp_cat_org_code');
        });

        Schema::create('import_shipments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_ship_org')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_imp_ship_branch')->restrictOnDelete();
            $table->string('number', 40);
            $table->string('name', 200);
            $table->foreignId('supplier_id')->constrained('suppliers', 'id', 'fk_imp_ship_supplier')->restrictOnDelete();
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            $table->string('shipment_type', 20);
            $table->string('shipping_method', 100)->nullable();
            $table->char('origin_country', 2)->nullable();
            $table->string('origin_port', 100)->nullable();
            $table->char('destination_country', 2)->nullable();
            $table->string('destination_port', 100)->nullable();
            $table->foreignId('destination_warehouse_id')->constrained('warehouses', 'id', 'fk_imp_ship_warehouse')->restrictOnDelete();
            $table->date('booking_date')->nullable();
            $table->date('dispatch_date')->nullable();
            $table->date('estimated_arrival_date')->nullable();
            $table->date('actual_arrival_date')->nullable();
            $table->date('customs_clearance_date')->nullable();
            $table->string('freight_forwarder', 150)->nullable();
            $table->string('shipping_agent', 150)->nullable();
            $table->string('tracking_reference', 100)->nullable();
            $table->string('bill_of_lading_number', 100)->nullable();
            $table->string('airway_bill_number', 100)->nullable();
            $table->string('container_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->text('internal_remarks')->nullable();
            $this->user($table, 'created_by', 'fk_imp_ship_created_by');
            $this->user($table, 'submitted_by', 'fk_imp_ship_submitted_by');
            $this->user($table, 'approved_by', 'fk_imp_ship_approved_by');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_imp_ship_org_number');
            $table->index(['organization_id', 'status'], 'idx_imp_ship_org_status');
            $table->index(['organization_id', 'supplier_id'], 'idx_imp_ship_org_supplier');
            $table->index(['organization_id', 'estimated_arrival_date'], 'idx_imp_ship_org_eta');
        });

        Schema::create('import_shipment_purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_spo_shipment')->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders', 'id', 'fk_imp_spo_order')->restrictOnDelete();
            $table->char('currency_code', 3);
            // Rate snapshot used to value receipts and the purchase cost of this order's items.
            $table->foreignId('exchange_rate_id')->nullable()->constrained('import_exchange_rates', 'id', 'fk_imp_spo_rate')->restrictOnDelete();
            $table->decimal('exchange_rate', 19, 8)->nullable();
            $table->timestamps();

            $table->unique(['import_shipment_id', 'purchase_order_id'], 'uq_imp_spo_shipment_order');
        });

        Schema::create('import_shipment_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_si_shipment')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices', 'id', 'fk_imp_si_invoice')->restrictOnDelete();
            $table->char('currency_code', 3);
            // The invoice's own conversion snapshot: never assumed equal to the order's.
            $table->foreignId('exchange_rate_id')->nullable()->constrained('import_exchange_rates', 'id', 'fk_imp_si_rate')->restrictOnDelete();
            $table->decimal('exchange_rate', 19, 8)->nullable();
            $table->timestamps();

            $table->unique(['import_shipment_id', 'supplier_invoice_id'], 'uq_imp_si_shipment_invoice');
        });

        Schema::create('import_shipment_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_item_org')->restrictOnDelete();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_item_shipment')->restrictOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines', 'id', 'fk_imp_item_po_line')->restrictOnDelete();
            $table->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices', 'id', 'fk_imp_item_invoice')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_imp_item_product')->restrictOnDelete();
            $table->string('part_number', 100);
            $table->string('description', 255);
            $table->string('supplier_product_reference', 100)->nullable();
            $table->string('unit_code', 20);
            $table->decimal('quantity_ordered', 19, 4);
            $table->decimal('quantity_shipped', 19, 4);
            $table->char('currency_code', 3);
            $table->decimal('unit_price', 19, 4);
            $table->decimal('line_value', 19, 4);
            $table->string('package_info', 150)->nullable();
            $table->decimal('weight_kg', 19, 4)->nullable();
            $table->decimal('volume_cbm', 19, 4)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['import_shipment_id', 'purchase_order_line_id'], 'uq_imp_item_shipment_po_line');
            $table->unique(['import_shipment_id', 'line_no'], 'uq_imp_item_shipment_line');
            $table->index('purchase_order_line_id', 'idx_imp_item_po_line');
        });

        Schema::create('import_shipment_grn_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_grn_shipment')->restrictOnDelete();
            $table->foreignId('goods_received_note_id')->constrained('goods_received_notes', 'id', 'fk_imp_grn_grn')->restrictOnDelete();
            $this->user($table, 'linked_by', 'fk_imp_grn_linked_by');
            $table->timestamps();

            // A receipt belongs to one shipment only: the same goods cannot be counted twice.
            $table->unique('goods_received_note_id', 'uq_imp_grn_grn');
            $table->index('import_shipment_id', 'idx_imp_grn_shipment');
        });

        Schema::create('import_landed_cost_calculations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_lcc_org')->restrictOnDelete();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_lcc_shipment')->restrictOnDelete();
            $table->string('number', 40);
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            $table->char('currency_code', 3);
            $table->decimal('purchase_total', 19, 4)->default(0);
            $table->decimal('capitalized_total', 19, 4)->default(0);
            $table->decimal('excluded_total', 19, 4)->default(0);
            $table->decimal('rounding_total', 19, 4)->default(0);
            $table->decimal('posted_total', 19, 4)->default(0);
            $table->decimal('unabsorbed_total', 19, 4)->default(0);
            // Everything needed to reproduce the figures: items, charges, rates, methods, basis values.
            $table->json('snapshot');
            $table->json('warnings')->nullable();
            $this->user($table, 'created_by', 'fk_imp_lcc_created_by');
            $this->user($table, 'submitted_by', 'fk_imp_lcc_submitted_by');
            $table->timestamp('submitted_at')->nullable();
            $this->user($table, 'approved_by', 'fk_imp_lcc_approved_by');
            $table->timestamp('approved_at')->nullable();
            $this->user($table, 'posted_by', 'fk_imp_lcc_posted_by');
            $table->timestamp('posted_at')->nullable();
            $this->user($table, 'reversed_by', 'fk_imp_lcc_reversed_by');
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_imp_lcc_org_number');
            $table->index(['organization_id', 'status'], 'idx_imp_lcc_org_status');
            $table->index(['import_shipment_id', 'status'], 'idx_imp_lcc_shipment_status');
        });

        Schema::create('import_shipment_costs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_cost_org')->restrictOnDelete();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_cost_shipment')->restrictOnDelete();
            $table->foreignId('import_cost_category_id')->constrained('import_cost_categories', 'id', 'fk_imp_cost_category')->restrictOnDelete();
            $table->string('description', 255);
            $table->string('vendor_name', 150)->nullable();
            $table->foreignId('vendor_supplier_id')->nullable()->constrained('suppliers', 'id', 'fk_imp_cost_vendor')->restrictOnDelete();
            // The Purchasing invoice that carries the liability; the cost never creates a second one.
            $table->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices', 'id', 'fk_imp_cost_invoice')->restrictOnDelete();
            $table->string('invoice_reference', 100)->nullable();
            $table->string('reference_document', 150)->nullable();
            $table->date('cost_date');
            $table->decimal('amount', 19, 4);
            $table->char('currency_code', 3);
            $table->foreignId('exchange_rate_id')->nullable()->constrained('import_exchange_rates', 'id', 'fk_imp_cost_rate')->restrictOnDelete();
            $table->decimal('exchange_rate', 19, 8);
            $table->decimal('base_amount', 19, 4);
            $table->string('capitalization_class', 30);
            $table->foreignId('classification_reviewed_by')->nullable()->constrained('users', 'id', 'fk_imp_cost_reviewed_by')->nullOnDelete();
            $table->timestamp('classification_reviewed_at')->nullable();
            $table->string('classification_note', 500)->nullable();
            $table->string('allocation_method', 20);
            // item ulid => base-currency amount, for the manual method (must equal base_amount).
            $table->json('manual_allocations')->nullable();
            // An estimate is never an official customs assessment; assessed amounts carry the document reference.
            $table->boolean('is_estimate')->default(false);
            $table->string('assessment_reference', 150)->nullable();
            $table->string('status', 20);
            $table->foreignId('landed_cost_calculation_id')->nullable()->constrained('import_landed_cost_calculations', 'id', 'fk_imp_cost_calc')->restrictOnDelete();
            $table->text('notes')->nullable();
            $this->user($table, 'created_by', 'fk_imp_cost_created_by');
            $table->timestamps();

            $table->index(['import_shipment_id', 'status'], 'idx_imp_cost_shipment_status');
            $table->index(['organization_id', 'cost_date'], 'idx_imp_cost_org_date');
            $table->index('landed_cost_calculation_id', 'idx_imp_cost_calc');
        });

        Schema::create('import_landed_cost_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_landed_cost_calculation_id')->constrained('import_landed_cost_calculations', 'id', 'fk_imp_lcl_calc')->restrictOnDelete();
            $table->foreignId('import_shipment_item_id')->constrained('import_shipment_items', 'id', 'fk_imp_lcl_item')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_imp_lcl_product')->restrictOnDelete();
            $table->decimal('quantity', 19, 4);
            $table->decimal('purchase_cost', 19, 4);
            $table->decimal('allocated_freight', 19, 4)->default(0);
            $table->decimal('allocated_customs', 19, 4)->default(0);
            $table->decimal('allocated_insurance', 19, 4)->default(0);
            $table->decimal('allocated_other', 19, 4)->default(0);
            $table->decimal('allocated_total', 19, 4)->default(0);
            $table->decimal('excluded_total', 19, 4)->default(0);
            $table->decimal('total_landed_cost', 19, 4)->default(0);
            $table->decimal('landed_unit_cost', 19, 4)->default(0);
            // Filled at posting: what part of the allocation reached the cost pool.
            $table->decimal('received_quantity', 19, 4)->nullable();
            $table->decimal('pool_quantity_at_posting', 19, 4)->nullable();
            $table->decimal('posted_value', 19, 4)->default(0);
            $table->decimal('unabsorbed_value', 19, 4)->default(0);
            $table->timestamps();

            $table->unique(['import_landed_cost_calculation_id', 'import_shipment_item_id'], 'uq_imp_lcl_calc_item');
        });

        Schema::create('import_cost_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_landed_cost_calculation_id')->constrained('import_landed_cost_calculations', 'id', 'fk_imp_alloc_calc')->restrictOnDelete();
            $table->foreignId('import_shipment_cost_id')->constrained('import_shipment_costs', 'id', 'fk_imp_alloc_cost')->restrictOnDelete();
            $table->foreignId('import_shipment_item_id')->constrained('import_shipment_items', 'id', 'fk_imp_alloc_item')->restrictOnDelete();
            $table->string('method', 20);
            $table->decimal('basis_value', 19, 6);
            $table->decimal('amount', 19, 4);
            // Part of the amount that came from distributing the rounding remainder.
            $table->decimal('rounding_adjustment', 19, 4)->default(0);
            $table->boolean('capitalized');
            $table->timestamps();

            $table->unique(['import_landed_cost_calculation_id', 'import_shipment_cost_id', 'import_shipment_item_id'], 'uq_imp_alloc_calc_cost_item');
        });

        Schema::create('import_landed_cost_postings', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_lcp_org')->restrictOnDelete();
            $table->foreignId('import_landed_cost_calculation_id')->constrained('import_landed_cost_calculations', 'id', 'fk_imp_lcp_calc')->restrictOnDelete();
            $table->string('kind', 10);
            $table->string('number', 40);
            $table->foreignId('stock_posting_id')->nullable()->constrained('stock_postings', 'id', 'fk_imp_lcp_posting')->restrictOnDelete();
            $table->decimal('total_value', 19, 4);
            $table->decimal('unabsorbed_value', 19, 4)->default(0);
            $table->string('reason', 500)->nullable();
            $this->user($table, 'posted_by', 'fk_imp_lcp_posted_by');
            $table->timestamp('created_at')->useCurrent();

            // A calculation is posted once and reversed once; a duplicate is impossible.
            $table->unique(['import_landed_cost_calculation_id', 'kind'], 'uq_imp_lcp_calc_kind');
            $table->unique(['organization_id', 'number'], 'uq_imp_lcp_org_number');
        });

        Schema::create('import_shipment_status_history', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_hist_org')->restrictOnDelete();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_hist_shipment')->restrictOnDelete();
            $table->string('action', 40);
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->string('reason', 500)->nullable();
            $this->user($table, 'actor_id', 'fk_imp_hist_actor');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['import_shipment_id', 'id'], 'idx_imp_hist_shipment');
        });

        Schema::create('import_attachments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_imp_att_org')->restrictOnDelete();
            $table->foreignId('import_shipment_id')->constrained('import_shipments', 'id', 'fk_imp_att_shipment')->restrictOnDelete();
            $table->foreignId('import_shipment_cost_id')->nullable()->constrained('import_shipment_costs', 'id', 'fk_imp_att_cost')->restrictOnDelete();
            $table->foreignId('file_record_id')->constrained('file_records', 'id', 'fk_imp_att_file')->restrictOnDelete();
            $table->string('document_type', 40);
            $table->string('notes', 500)->nullable();
            $this->user($table, 'attached_by', 'fk_imp_att_attached_by');
            $table->timestamp('removed_at')->nullable();
            $this->user($table, 'removed_by', 'fk_imp_att_removed_by');
            $table->string('removal_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['import_shipment_id', 'removed_at'], 'idx_imp_att_shipment');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE import_exchange_rates ADD CONSTRAINT chk_imp_rates_positive CHECK (rate > 0)');
            DB::statement('ALTER TABLE import_shipment_items ADD CONSTRAINT chk_imp_items_qty CHECK (quantity_shipped > 0)');
            DB::statement('ALTER TABLE import_shipment_costs ADD CONSTRAINT chk_imp_costs_amount CHECK (amount > 0 AND exchange_rate > 0 AND base_amount > 0)');
        }
    }

    public function down(): void
    {
        foreach ([
            'import_attachments', 'import_shipment_status_history', 'import_landed_cost_postings', 'import_cost_allocations',
            'import_landed_cost_lines', 'import_shipment_costs', 'import_landed_cost_calculations', 'import_shipment_grn_links',
            'import_shipment_items', 'import_shipment_invoices', 'import_shipment_purchase_orders', 'import_shipments',
            'import_cost_categories', 'import_exchange_rates',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
