<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit module.
 *
 * audit_logs      - immutable record of state-changing business actions (who changed what).
 * activity_events - non-mutating but noteworthy access, e.g. a sensitive file download.
 *
 * Both are append-only. The application model refuses updates/deletes and, on
 * MySQL, BEFORE UPDATE / BEFORE DELETE triggers reject modification at database
 * level so that even raw queries from the application user cannot rewrite history.
 * Retention/archival must be done by a DBA account (see docs/SECURITY.md).
 *
 * Creating triggers with binary logging on needs SUPER (or
 * log_bin_trust_function_creators=1) for the migrating account. Where that is
 * impossible, set AUDIT_DB_TRIGGERS=false explicitly and apply
 * database/sql/audit_immutability.sql as a DBA instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('actor_id')->nullable()
                ->constrained('users', 'id', 'fk_audit_logs_actor')
                ->restrictOnDelete();
            $table->string('event', 100);
            $table->string('module', 50);
            $table->string('auditable_type', 100)->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->char('auditable_ulid', 26)->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            // "History of this record" view.
            $table->index(['auditable_type', 'auditable_id', 'created_at'], 'idx_audit_subject_time');
            // "What did this user do" view.
            $table->index(['actor_id', 'created_at'], 'idx_audit_actor_time');
            // Audit screen filtered by module / event within a date range.
            $table->index(['module', 'created_at'], 'idx_audit_module_time');
            $table->index(['event', 'created_at'], 'idx_audit_event_time');
            $table->index('created_at', 'idx_audit_time');
            $table->index('correlation_id', 'idx_audit_correlation');
        });

        Schema::create('activity_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()
                ->constrained('users', 'id', 'fk_activity_events_actor')
                ->restrictOnDelete();
            $table->string('event', 100);
            $table->string('subject_type', 100)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['actor_id', 'created_at'], 'idx_activity_actor_time');
            $table->index(['subject_type', 'subject_id', 'created_at'], 'idx_activity_subject_time');
            $table->index(['event', 'created_at'], 'idx_activity_event_time');
        });

        if (DB::getDriverName() === 'mysql' && config('erp.audit.db_triggers')) {
            foreach (['audit_logs', 'activity_events'] as $tableName) {
                DB::unprepared("
                    CREATE TRIGGER trg_{$tableName}_no_update BEFORE UPDATE ON {$tableName}
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$tableName} is append-only'
                ");
                DB::unprepared("
                    CREATE TRIGGER trg_{$tableName}_no_delete BEFORE DELETE ON {$tableName}
                    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$tableName} is append-only'
                ");
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (['audit_logs', 'activity_events'] as $tableName) {
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$tableName}_no_update");
                DB::unprepared("DROP TRIGGER IF EXISTS trg_{$tableName}_no_delete");
            }
        }

        Schema::dropIfExists('activity_events');
        Schema::dropIfExists('audit_logs');
    }
};
