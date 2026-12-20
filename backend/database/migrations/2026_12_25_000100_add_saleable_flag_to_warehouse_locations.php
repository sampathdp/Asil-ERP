<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quarantine and damaged stock (Stage 2.7) lives in ordinary warehouse locations
 * flagged as not saleable. Stock there is counted on hand but is never available
 * to reserve or dispatch. Existing locations stay saleable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_locations', function (Blueprint $table) {
            $table->boolean('is_saleable')->default(true)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_locations', function (Blueprint $table) {
            $table->dropColumn('is_saleable');
        });
    }
};
