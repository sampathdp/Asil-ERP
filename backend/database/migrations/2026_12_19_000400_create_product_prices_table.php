<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pricing module: append-only price history per product and price type.
 *
 * A price change inserts a row; nothing is overwritten. The current price of a
 * type is the latest row whose effective_from is on or before the business
 * date (organisation time zone), ties broken by the newest row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_product_prices_organization')
                ->restrictOnDelete();
            $table->foreignId('product_id')
                ->constrained('products', 'id', 'fk_product_prices_product')
                ->restrictOnDelete();
            $table->string('price_type', 30);
            $table->decimal('amount', 19, 4);
            $table->char('currency_code', 3);
            $table->date('effective_from');
            $table->string('reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_product_prices_created_by')
                ->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_id', 'price_type', 'effective_from', 'id'], 'idx_product_prices_lookup');
            $table->index(['organization_id', 'effective_from'], 'idx_product_prices_org_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_prices');
    }
};
