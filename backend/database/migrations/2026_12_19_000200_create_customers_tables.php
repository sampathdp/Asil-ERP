<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customers module: shops and their representative assignment history.
 *
 * - Codes come from the shop_reference document sequence.
 * - The credit limit is money: DECIMAL(19,4) + ISO currency (MoneyCast).
 * - sales_representative_id is the current assignment; every change (including
 *   the first) is also written to customer_representative_assignments, which
 *   is append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_customers_organization')
                ->restrictOnDelete();
            $table->string('code', 30);
            $table->string('shop_name', 150);
            $table->string('owner_name', 150);
            $table->string('br_number', 50)->nullable();
            $table->foreignId('br_document_file_id')->nullable()
                ->constrained('file_records', 'id', 'fk_customers_br_file')
                ->restrictOnDelete();
            $table->string('owner_nic_number', 12)->nullable();
            $table->foreignId('owner_nic_file_id')->nullable()
                ->constrained('file_records', 'id', 'fk_customers_owner_nic_file')
                ->restrictOnDelete();
            $table->string('address_line1', 191);
            $table->string('address_line2', 191)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 50)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('phone', 30);
            $table->string('email', 191)->nullable();
            $table->string('whatsapp_number', 30)->nullable();
            $table->foreignId('sales_representative_id')->nullable()
                ->constrained('sales_representatives', 'id', 'fk_customers_sales_rep')
                ->restrictOnDelete();
            $table->decimal('credit_limit', 19, 4)->default(0);
            $table->char('currency_code', 3);
            $table->unsignedSmallInteger('credit_period_days');
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('approved_by')->nullable()
                ->constrained('users', 'id', 'fk_customers_approved_by')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_customers_created_by')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_customers_org_code');
            // NULLs do not collide: customers without a BR number are allowed.
            $table->unique(['organization_id', 'br_number'], 'uq_customers_org_br');
            $table->index(['organization_id', 'status', 'shop_name'], 'idx_customers_org_status_name');
            $table->index(['organization_id', 'sales_representative_id', 'status'], 'idx_customers_org_rep');
            $table->index(['organization_id', 'district'], 'idx_customers_org_district');
            $table->index(['organization_id', 'phone'], 'idx_customers_org_phone');
        });

        Schema::create('customer_representative_assignments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('customer_id')
                ->constrained('customers', 'id', 'fk_cust_rep_assign_customer')
                ->restrictOnDelete();
            $table->foreignId('from_sales_representative_id')->nullable()
                ->constrained('sales_representatives', 'id', 'fk_cust_rep_assign_from')
                ->restrictOnDelete();
            $table->foreignId('to_sales_representative_id')->nullable()
                ->constrained('sales_representatives', 'id', 'fk_cust_rep_assign_to')
                ->restrictOnDelete();
            $table->string('reason', 500);
            $table->foreignId('assigned_by')->nullable()
                ->constrained('users', 'id', 'fk_cust_rep_assign_assigned_by')
                ->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['customer_id', 'created_at'], 'idx_cust_rep_assign_customer_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_representative_assignments');
        Schema::dropIfExists('customers');
    }
};
