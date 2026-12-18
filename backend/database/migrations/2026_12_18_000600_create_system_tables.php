<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * System module: document numbering, idempotency, settings and notification
 * preferences.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Configuration of a numbering series (one per organization + document type).
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_doc_sequences_organization')
                ->restrictOnDelete();
            $table->string('document_type', 50);
            $table->string('name', 100);
            $table->string('prefix', 20);
            $table->string('format', 100);
            $table->unsignedTinyInteger('padding')->default(6);
            $table->string('reset_period', 10)->default('yearly');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'document_type'], 'uq_doc_sequences_org_type');
        });

        // Counter per period (e.g. '2026', '2026-12' or 'all'). Rows are created on
        // demand and incremented under a row lock - never MAX(id)+1.
        Schema::create('document_sequence_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_sequence_id')
                ->constrained('document_sequences', 'id', 'fk_doc_counters_sequence')
                ->restrictOnDelete();
            $table->string('period_key', 10);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['document_sequence_id', 'period_key'], 'uq_doc_counters_sequence_period');
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users', 'id', 'fk_idempotency_user')
                ->cascadeOnDelete();
            $table->string('idempotency_key', 100);
            $table->string('request_method', 10);
            $table->string('request_path', 255);
            $table->char('request_hash', 64);
            $table->string('status', 20);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key'], 'uq_idempotency_user_key');
            $table->index('expires_at', 'idx_idempotency_expires');
        });

        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value');
            $table->string('description', 255)->nullable();
            $table->foreignId('updated_by')->nullable()
                ->constrained('users', 'id', 'fk_system_settings_updated_by')
                ->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users', 'id', 'fk_notification_prefs_user')
                ->cascadeOnDelete();
            $table->string('notification_type', 100);
            $table->string('channel', 20);
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'notification_type', 'channel'], 'uq_notification_prefs');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('document_sequence_counters');
        Schema::dropIfExists('document_sequences');
    }
};
