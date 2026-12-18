<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Warehouses module: stock-holding sites, their location tree (zone > aisle >
 * rack > shelf > bin) and opening stock preparation.
 *
 * Opening stock batches are prepared and submitted here; they do not change
 * any stock balance. Posting them into a stock ledger belongs to the inventory
 * phase.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_warehouses_organization')
                ->restrictOnDelete();
            $table->foreignId('branch_id')
                ->constrained('branches', 'id', 'fk_warehouses_branch')
                ->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('address_line1', 191)->nullable();
            $table->string('address_line2', 191)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 50)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_warehouses_org_code');
            $table->index(['organization_id', 'is_active', 'name'], 'idx_warehouses_org_active_name');
        });

        Schema::create('warehouse_locations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('warehouse_id')
                ->constrained('warehouses', 'id', 'fk_wh_locations_warehouse')
                ->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_wh_locations_parent')
                ->restrictOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('type', 20);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code'], 'uq_wh_locations_wh_code');
        });

        Schema::create('opening_stock_batches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_os_batches_organization')
                ->restrictOnDelete();
            $table->foreignId('warehouse_id')
                ->constrained('warehouses', 'id', 'fk_os_batches_warehouse')
                ->restrictOnDelete();
            $table->date('as_of_date');
            $table->string('status', 20);
            $table->string('notes', 1000)->nullable();
            $table->foreignId('prepared_by')->nullable()
                ->constrained('users', 'id', 'fk_os_batches_prepared_by')
                ->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()
                ->constrained('users', 'id', 'fk_os_batches_submitted_by')
                ->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'status', 'created_at'], 'idx_os_batches_org_status_time');
        });

        Schema::create('opening_stock_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('opening_stock_batch_id')
                ->constrained('opening_stock_batches', 'id', 'fk_os_lines_batch')
                ->cascadeOnDelete();
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_os_lines_product')
                ->restrictOnDelete();
            $table->foreignId('warehouse_location_id')->nullable()
                ->constrained('warehouse_locations', 'id', 'fk_os_lines_location')
                ->restrictOnDelete();
            $table->decimal('quantity', 19, 4);
            $table->decimal('unit_cost', 19, 4)->nullable();
            $table->char('currency_code', 3);
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['opening_stock_batch_id', 'product_id'], 'idx_os_lines_batch_product');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_stock_lines');
        Schema::dropIfExists('opening_stock_batches');
        Schema::dropIfExists('warehouse_locations');
        Schema::dropIfExists('warehouses');
    }
};
