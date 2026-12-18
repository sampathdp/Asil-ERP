<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products module: categories (tree), units of measure and the product master.
 *
 * Part numbers are unique per organisation after normalisation (letters and
 * digits only, upper-case) so "ABC-123", "abc 123" and "ABC123" cannot be
 * registered as three different parts. The typed part number is kept for
 * display.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_product_categories_organization')
                ->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()
                ->constrained('product_categories', 'id', 'fk_product_categories_parent')
                ->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_product_categories_org_code');
            $table->index(['organization_id', 'is_active', 'name'], 'idx_product_categories_org_active_name');
        });

        Schema::create('units_of_measure', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_units_organization')
                ->restrictOnDelete();
            $table->string('code', 10);
            $table->string('name', 50);
            // Whether quantities in this unit may have decimals (litres yes, pieces no).
            $table->boolean('allows_decimal')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_units_org_code');
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_products_organization')
                ->restrictOnDelete();
            $table->string('part_number', 60);
            $table->string('part_number_normalized', 60);
            $table->string('description', 255);
            $table->text('details')->nullable();
            $table->foreignId('category_id')->nullable()
                ->constrained('product_categories', 'id', 'fk_products_category')
                ->restrictOnDelete();
            $table->foreignId('unit_of_measure_id')
                ->constrained('units_of_measure', 'id', 'fk_products_unit')
                ->restrictOnDelete();
            $table->string('barcode', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_products_created_by')
                ->nullOnDelete();
            $table->timestamps();

            // Also serves prefix search on normalised part numbers.
            $table->unique(['organization_id', 'part_number_normalized'], 'uq_products_org_part_number');
            $table->unique(['organization_id', 'barcode'], 'uq_products_org_barcode');
            $table->index(['organization_id', 'is_active', 'description'], 'idx_products_org_active_desc');
            $table->index(['organization_id', 'category_id'], 'idx_products_org_category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
        Schema::dropIfExists('units_of_measure');
        Schema::dropIfExists('product_categories');
    }
};
