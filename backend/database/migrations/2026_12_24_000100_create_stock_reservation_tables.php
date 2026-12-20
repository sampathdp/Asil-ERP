<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 2.6: stock reservations (ADR-052). A reservation earmarks quantity at
 * one warehouse for one document line; it never changes stock balances.
 * Outstanding = quantity - released - consumed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'fk_resv_organization')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses', 'id', 'fk_resv_warehouse')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_resv_product')->restrictOnDelete();
            $table->string('source_type', 60);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('source_line_id');
            $table->decimal('quantity', 19, 4);
            $table->decimal('quantity_released', 19, 4)->default(0);
            $table->decimal('quantity_consumed', 19, 4)->default(0);
            $table->string('status', 20);
            $table->foreignId('reserved_by')->nullable()->constrained('users', 'id', 'fk_resv_reserved_by')->nullOnDelete();
            $table->timestamps();

            // One reservation row per document line; changes are events.
            $table->unique(['source_type', 'source_line_id'], 'uq_resv_source_line');
            $table->index(['organization_id', 'warehouse_id', 'product_id', 'status'], 'idx_resv_availability');
            $table->index(['source_type', 'source_id'], 'idx_resv_source');
        });

        Schema::create('stock_reservation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_reservation_id')->constrained('stock_reservations', 'id', 'fk_resv_event_resv')->restrictOnDelete();
            $table->string('event', 20); // reserved | released | consumed
            $table->decimal('quantity', 19, 4);
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users', 'id', 'fk_resv_event_actor')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index('stock_reservation_id', 'idx_resv_event_resv');
        });

        DB::statement('ALTER TABLE stock_reservations ADD CONSTRAINT chk_resv_quantities CHECK (quantity > 0 AND quantity_released >= 0 AND quantity_consumed >= 0 AND quantity_released + quantity_consumed <= quantity)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservation_events');
        Schema::dropIfExists('stock_reservations');
    }
};
