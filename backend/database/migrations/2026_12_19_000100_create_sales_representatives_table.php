<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SalesRepresentatives module: field sales representatives.
 *
 * Codes come from the sales_rep_reference document sequence. A representative
 * may be linked to one login account (user_id). The NIC copy is a file record
 * of category identity_document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_representatives', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_sales_reps_organization')
                ->restrictOnDelete();
            $table->string('code', 30);
            $table->foreignId('user_id')->nullable()
                ->constrained('users', 'id', 'fk_sales_reps_user')
                ->nullOnDelete();
            $table->string('name', 150);
            $table->string('nic_number', 12);
            $table->string('phone', 30);
            $table->string('email', 191)->nullable();
            $table->string('address_line1', 191);
            $table->string('address_line2', 191)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 50)->nullable();
            $table->foreignId('nic_document_file_id')->nullable()
                ->constrained('file_records', 'id', 'fk_sales_reps_nic_file')
                ->restrictOnDelete();
            $table->string('status', 30);
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('approved_by')->nullable()
                ->constrained('users', 'id', 'fk_sales_reps_approved_by')
                ->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_sales_reps_created_by')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_sales_reps_org_code');
            $table->unique(['organization_id', 'nic_number'], 'uq_sales_reps_org_nic');
            $table->unique('user_id', 'uq_sales_reps_user');
            // Default list: organisation, filtered by status, ordered by name.
            $table->index(['organization_id', 'status', 'name'], 'idx_sales_reps_org_status_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_representatives');
    }
};
