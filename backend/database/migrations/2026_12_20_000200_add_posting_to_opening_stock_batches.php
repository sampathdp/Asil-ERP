<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opening stock batches can now be posted to the stock ledger (status
 * "posted", final) and reversed (status "reversed"). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opening_stock_batches', function (Blueprint $table) {
            $table->string('reference_number', 40)->nullable()->after('status');
            $table->foreignId('posted_by')->nullable()->after('submitted_at')
                ->constrained('users', 'id', 'fk_os_batches_posted_by')
                ->nullOnDelete();
            $table->timestamp('posted_at')->nullable()->after('posted_by');
            $table->foreignId('stock_posting_id')->nullable()->after('posted_at')
                ->constrained('stock_postings', 'id', 'fk_os_batches_posting')
                ->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->after('stock_posting_id')
                ->constrained('users', 'id', 'fk_os_batches_reversed_by')
                ->nullOnDelete();
            $table->timestamp('reversed_at')->nullable()->after('reversed_by');
            $table->string('reversal_reason', 500)->nullable()->after('reversed_at');
            $table->foreignId('reversal_posting_id')->nullable()->after('reversal_reason')
                ->constrained('stock_postings', 'id', 'fk_os_batches_reversal_posting')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('opening_stock_batches', function (Blueprint $table) {
            $table->dropForeign('fk_os_batches_posted_by');
            $table->dropForeign('fk_os_batches_posting');
            $table->dropForeign('fk_os_batches_reversed_by');
            $table->dropForeign('fk_os_batches_reversal_posting');
            $table->dropColumn([
                'reference_number', 'posted_by', 'posted_at', 'stock_posting_id',
                'reversed_by', 'reversed_at', 'reversal_reason', 'reversal_posting_id',
            ]);
        });
    }
};
