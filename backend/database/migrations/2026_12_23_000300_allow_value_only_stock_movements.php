<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-048: landed-cost adjustments are value-only stock movements. The
 * one-directional CHECK keeps its rule for every quantity movement and admits
 * a zero-quantity movement only for the two landed-cost movement types.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT chk_stock_movements_direction');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT chk_stock_movements_direction CHECK ((quantity_in > 0 AND quantity_out = 0) OR (quantity_out > 0 AND quantity_in = 0) OR (quantity_in = 0 AND quantity_out = 0 AND movement_type IN ('landed_cost_in', 'landed_cost_out')))");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement('ALTER TABLE stock_movements DROP CONSTRAINT chk_stock_movements_direction');
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT chk_stock_movements_direction CHECK ((quantity_in > 0 AND quantity_out = 0) OR (quantity_out > 0 AND quantity_in = 0))');
    }
};
