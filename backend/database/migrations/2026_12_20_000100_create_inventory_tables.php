<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory module (Stage 2.1): the stock ledger, balances, cost pools and the
 * stock documents (adjustments, transfers, transfer receipts).
 *
 * - stock_postings / stock_movements are append-only (model guards plus MySQL
 *   triggers, like the audit tables; see config erp.audit.db_triggers).
 * - stock_balances and product_cost_pools are maintained in the same
 *   transaction as every movement; CHECK constraints keep them non-negative.
 * - uq_stock_postings_source makes posting the same document twice impossible
 *   at database level, whatever the client sends.
 */
return new class extends Migration
{
    private const LEDGER_TABLES = ['stock_postings', 'stock_movements'];

    public function up(): void
    {
        Schema::create('stock_postings', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_stock_postings_organization')
                ->restrictOnDelete();
            $table->foreignId('branch_id')
                ->constrained('branches', 'id', 'fk_stock_postings_branch')
                ->restrictOnDelete();
            $table->foreignId('warehouse_id')
                ->constrained('warehouses', 'id', 'fk_stock_postings_warehouse')
                ->restrictOnDelete();
            $table->string('posting_type', 30);
            $table->string('source_type', 50);
            $table->unsignedBigInteger('source_id');
            $table->char('source_ulid', 26);
            $table->string('reference_number', 40);
            $table->date('transaction_date');
            $table->foreignId('posted_by')
                ->constrained('users', 'id', 'fk_stock_postings_posted_by')
                ->restrictOnDelete();
            $table->timestamp('posted_at', 6);
            $table->foreignId('reverses_posting_id')->nullable()
                ->constrained('stock_postings', 'id', 'fk_stock_postings_reverses')
                ->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['organization_id', 'source_type', 'source_id', 'posting_type'], 'uq_stock_postings_source');
            $table->unique('reverses_posting_id', 'uq_stock_postings_reverses');
            $table->index(['organization_id', 'transaction_date'], 'idx_stock_postings_org_date');
            $table->index(['organization_id', 'posting_type', 'transaction_date'], 'idx_stock_postings_org_type_date');
            $table->index(['organization_id', 'reference_number'], 'idx_stock_postings_org_reference');
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_stock_movements_organization')
                ->restrictOnDelete();
            $table->foreignId('branch_id')
                ->constrained('branches', 'id', 'fk_stock_movements_branch')
                ->restrictOnDelete();
            $table->foreignId('stock_posting_id')
                ->constrained('stock_postings', 'id', 'fk_stock_movements_posting')
                ->restrictOnDelete();
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_stock_movements_product')
                ->restrictOnDelete();
            $table->foreignId('warehouse_id')
                ->constrained('warehouses', 'id', 'fk_stock_movements_warehouse')
                ->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_stock_movements_location')
                ->restrictOnDelete();
            $table->foreignId('unit_of_measure_id')
                ->constrained('units_of_measure', 'id', 'fk_stock_movements_unit')
                ->restrictOnDelete();
            $table->string('movement_type', 30);
            $table->decimal('quantity_in', 19, 4)->default(0);
            $table->decimal('quantity_out', 19, 4)->default(0);
            $table->decimal('unit_cost', 19, 4);
            $table->decimal('total_value', 19, 4);
            $table->char('currency_code', 3);
            // Quantity of this product at this warehouse/location after the movement
            // (null for movements that do not touch a balance, e.g. transfer loss).
            $table->decimal('balance_quantity_after', 19, 4)->nullable();
            // Organisation-wide cost pool of the product after the movement.
            $table->decimal('pool_quantity_after', 19, 4);
            $table->decimal('pool_value_after', 19, 4);
            $table->foreignId('reverses_movement_id')->nullable()
                ->constrained('stock_movements', 'id', 'fk_stock_movements_reverses')
                ->restrictOnDelete();
            $table->char('source_line_ulid', 26)->nullable();
            $table->string('reference_number', 40);
            $table->date('transaction_date');
            $table->foreignId('posted_by')
                ->constrained('users', 'id', 'fk_stock_movements_posted_by')
                ->restrictOnDelete();
            $table->timestamp('posted_at', 6);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'product_id', 'id'], 'idx_stock_movements_org_product');
            $table->index(['organization_id', 'warehouse_id', 'transaction_date'], 'idx_stock_movements_org_wh_date');
            $table->index(['organization_id', 'movement_type', 'transaction_date'], 'idx_stock_movements_org_type_date');
            $table->index(['organization_id', 'transaction_date'], 'idx_stock_movements_org_date');
            $table->index(['organization_id', 'reference_number'], 'idx_stock_movements_org_reference');
        });

        Schema::create('stock_balances', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_stock_balances_organization')
                ->restrictOnDelete();
            $table->foreignId('warehouse_id')
                ->constrained('warehouses', 'id', 'fk_stock_balances_warehouse')
                ->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_stock_balances_location')
                ->restrictOnDelete();
            // NULL location (stock not assigned to a location) cannot take part in a
            // unique key, so the key uses 0 for it.
            $table->unsignedBigInteger('location_key')->storedAs('IFNULL(`warehouse_location_id`, 0)');
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_stock_balances_product')
                ->restrictOnDelete();
            $table->decimal('quantity_on_hand', 19, 4)->default(0);
            $table->foreignId('last_movement_id')->nullable()
                ->constrained('stock_movements', 'id', 'fk_stock_balances_last_movement')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['warehouse_id', 'location_key', 'product_id'], 'uq_stock_balances_wh_location_product');
            $table->index(['organization_id', 'product_id'], 'idx_stock_balances_org_product');
        });

        Schema::create('product_cost_pools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_cost_pools_organization')
                ->restrictOnDelete();
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_cost_pools_product')
                ->restrictOnDelete();
            // On hand in every warehouse plus in transit between warehouses.
            $table->decimal('quantity', 19, 4)->default(0);
            $table->decimal('total_value', 19, 4)->default(0);
            $table->char('currency_code', 3);
            $table->foreignId('last_movement_id')->nullable()
                ->constrained('stock_movements', 'id', 'fk_cost_pools_last_movement')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique('product_id', 'uq_cost_pools_product');
            $table->index(['organization_id', 'product_id'], 'idx_cost_pools_org_product');
        });

        Schema::create('stock_adjustments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_stock_adjustments_organization')
                ->restrictOnDelete();
            $table->foreignId('warehouse_id')
                ->constrained('warehouses', 'id', 'fk_stock_adjustments_warehouse')
                ->restrictOnDelete();
            $table->string('number', 40);
            $table->date('transaction_date');
            $table->string('reason', 30);
            $table->string('notes', 1000)->nullable();
            $table->string('status', 20);
            $table->string('status_reason', 500)->nullable();
            foreach (['created', 'submitted', 'approved', 'rejected', 'cancelled', 'reversed'] as $step) {
                $table->foreignId("{$step}_by")->nullable()
                    ->constrained('users', 'id', "fk_stock_adjustments_{$step}_by")
                    ->nullOnDelete();
                if ($step !== 'created') {
                    $table->timestamp("{$step}_at")->nullable();
                }
            }
            $table->foreignId('stock_posting_id')->nullable()
                ->constrained('stock_postings', 'id', 'fk_stock_adjustments_posting')
                ->restrictOnDelete();
            $table->foreignId('reversal_posting_id')->nullable()
                ->constrained('stock_postings', 'id', 'fk_stock_adjustments_reversal')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_stock_adjustments_org_number');
            $table->index(['organization_id', 'status', 'created_at'], 'idx_stock_adjustments_org_status_time');
            $table->index(['organization_id', 'transaction_date'], 'idx_stock_adjustments_org_date');
        });

        Schema::create('stock_adjustment_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('stock_adjustment_id')
                ->constrained('stock_adjustments', 'id', 'fk_adj_lines_adjustment')
                ->cascadeOnDelete();
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_adj_lines_product')
                ->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_adj_lines_location')
                ->restrictOnDelete();
            $table->string('direction', 10);
            $table->decimal('quantity', 19, 4);
            // Used only for an increase when the product has no stock anywhere
            // (no average cost exists); see decision B7.
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->char('currency_code', 3);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['stock_adjustment_id', 'product_id'], 'idx_adj_lines_adjustment_product');
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_stock_transfers_organization')
                ->restrictOnDelete();
            $table->string('number', 40);
            $table->foreignId('source_warehouse_id')
                ->constrained('warehouses', 'id', 'fk_stock_transfers_source')
                ->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')
                ->constrained('warehouses', 'id', 'fk_stock_transfers_destination')
                ->restrictOnDelete();
            $table->date('transaction_date');
            $table->string('notes', 1000)->nullable();
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            foreach (['created', 'submitted', 'approved', 'rejected', 'cancelled', 'dispatched', 'closed'] as $step) {
                $table->foreignId("{$step}_by")->nullable()
                    ->constrained('users', 'id', "fk_stock_transfers_{$step}_by")
                    ->nullOnDelete();
                if ($step !== 'created') {
                    $table->timestamp("{$step}_at")->nullable();
                }
            }
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('dispatch_posting_id')->nullable()
                ->constrained('stock_postings', 'id', 'fk_stock_transfers_dispatch_posting')
                ->restrictOnDelete();
            $table->foreignId('loss_posting_id')->nullable()
                ->constrained('stock_postings', 'id', 'fk_stock_transfers_loss_posting')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'number'], 'uq_stock_transfers_org_number');
            $table->index(['organization_id', 'status', 'created_at'], 'idx_stock_transfers_org_status_time');
            $table->index(['organization_id', 'transaction_date'], 'idx_stock_transfers_org_date');
        });

        Schema::create('stock_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('stock_transfer_id')
                ->constrained('stock_transfers', 'id', 'fk_trf_lines_transfer')
                ->cascadeOnDelete();
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_trf_lines_product')
                ->restrictOnDelete();
            $table->foreignId('source_location_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_trf_lines_source_location')
                ->restrictOnDelete();
            $table->foreignId('destination_location_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_trf_lines_destination_location')
                ->restrictOnDelete();
            $table->decimal('quantity', 19, 4);
            $table->decimal('dispatched_quantity', 19, 4)->default(0);
            $table->decimal('received_quantity', 19, 4)->default(0);
            $table->decimal('lost_quantity', 19, 4)->default(0);
            // Cost per unit when it left the source warehouse; receipts use it.
            $table->decimal('dispatch_unit_cost', 19, 4)->nullable();
            $table->char('currency_code', 3);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['stock_transfer_id', 'product_id'], 'idx_trf_lines_transfer_product');
        });

        Schema::create('stock_transfer_receipts', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_trf_receipts_organization')
                ->restrictOnDelete();
            $table->foreignId('stock_transfer_id')
                ->constrained('stock_transfers', 'id', 'fk_trf_receipts_transfer')
                ->restrictOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('reference_number', 40);
            $table->date('transaction_date');
            $table->string('notes', 500)->nullable();
            $table->foreignId('received_by')->nullable()
                ->constrained('users', 'id', 'fk_trf_receipts_received_by')
                ->nullOnDelete();
            $table->timestamp('received_at');
            $table->foreignId('stock_posting_id')->nullable()
                ->constrained('stock_postings', 'id', 'fk_trf_receipts_posting')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['stock_transfer_id', 'sequence'], 'uq_trf_receipts_transfer_sequence');
        });

        Schema::create('stock_transfer_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_receipt_id')
                ->constrained('stock_transfer_receipts', 'id', 'fk_trf_receipt_lines_receipt')
                ->cascadeOnDelete();
            $table->foreignId('stock_transfer_line_id')
                ->constrained('stock_transfer_lines', 'id', 'fk_trf_receipt_lines_line')
                ->restrictOnDelete();
            $table->decimal('quantity', 19, 4);
            $table->timestamps();

            $table->unique(['stock_transfer_receipt_id', 'stock_transfer_line_id'], 'uq_trf_receipt_lines_receipt_line');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT chk_stock_movements_direction CHECK ((quantity_in > 0 AND quantity_out = 0) OR (quantity_out > 0 AND quantity_in = 0))');
            DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT chk_stock_movements_value CHECK (unit_cost >= 0 AND total_value >= 0)');
            DB::statement('ALTER TABLE stock_balances ADD CONSTRAINT chk_stock_balances_non_negative CHECK (quantity_on_hand >= 0)');
            DB::statement('ALTER TABLE product_cost_pools ADD CONSTRAINT chk_cost_pools_non_negative CHECK (quantity >= 0 AND total_value >= 0)');

            if (config('erp.audit.db_triggers')) {
                foreach (self::LEDGER_TABLES as $tableName) {
                    DB::unprepared("
                        CREATE TRIGGER trg_{$tableName}_no_update BEFORE UPDATE ON {$tableName}
                        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$tableName} is append-only'
                    ");
                    DB::unprepared("
                        CREATE TRIGGER trg_{$tableName}_no_delete BEFORE DELETE ON {$tableName}
                        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$tableName} is append-only'
                    ");
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (self::LEDGER_TABLES as $tableName) {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$tableName}_no_update");
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$tableName}_no_delete");
            }
        }

        Schema::dropIfExists('stock_transfer_receipt_lines');
        Schema::dropIfExists('stock_transfer_receipts');
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('stock_adjustment_lines');
        Schema::dropIfExists('stock_adjustments');
        Schema::dropIfExists('product_cost_pools');
        Schema::dropIfExists('stock_balances');
        // Ledger rows reference each other; the triggers are gone, so drop works.
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_postings');
    }
};
