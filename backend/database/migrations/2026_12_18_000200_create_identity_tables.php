<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identity module: users, password resets, server-side sessions and
 * authentication (security) events.
 *
 * Users are never hard-deleted: they are referenced by audit logs and, later, by
 * every business document. Access is removed by deactivation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_users_organization')
                ->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()
                ->constrained('branches', 'id', 'fk_users_branch')
                ->restrictOnDelete();
            $table->string('name', 150);
            $table->string('email', 191)->unique();
            $table->string('phone', 30)->nullable();
            $table->string('password');
            $table->string('status', 20)->default('active');
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->string('last_login_ip', 45)->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->foreignId('created_by')->nullable()
                ->constrained('users', 'id', 'fk_users_created_by')
                ->nullOnDelete();
            $table->rememberToken();
            $table->timestamps();

            // User management list: filter by organization + status, sort by name.
            $table->index(['organization_id', 'status', 'name'], 'idx_users_org_status_name');
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email', 191)->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()
                ->constrained('users', 'id', 'fk_sessions_user')
                ->cascadeOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('authentication_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()
                ->constrained('users', 'id', 'fk_auth_events_user')
                ->nullOnDelete();
            $table->string('event', 40);
            $table->string('email', 191)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('correlation_id', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'created_at'], 'idx_auth_events_user_time');
            $table->index(['event', 'created_at'], 'idx_auth_events_event_time');
            $table->index(['ip_address', 'created_at'], 'idx_auth_events_ip_time');
        });

        // organization_settings is created before users exist; link its editor now.
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->foreign('updated_by', 'fk_org_settings_updated_by')
                ->references('id')->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('organization_settings', function (Blueprint $table) {
            $table->dropForeign('fk_org_settings_updated_by');
        });
        Schema::dropIfExists('authentication_events');
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
