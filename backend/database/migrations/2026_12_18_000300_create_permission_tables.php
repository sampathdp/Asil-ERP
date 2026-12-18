<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access control tables, used by spatie/laravel-permission.
 *
 * Mapping to the planned names: role_permissions = role_has_permissions,
 * user_roles = model_has_roles, user_permission_overrides = model_has_permissions
 * (direct grants). The package's polymorphic model_type/model_id pivot is kept
 * because it is how the package works; only App users are ever assigned.
 *
 * Roles get a public ULID, a description and an is_system flag (system roles
 * cannot be renamed or deleted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('guard_name', 50);
            $table->timestamps();

            $table->unique(['name', 'guard_name'], 'uq_permissions_name_guard');
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('name', 100);
            $table->string('display_name', 100);
            $table->string('description', 255)->nullable();
            $table->boolean('is_system')->default(false);
            $table->string('guard_name', 50);
            $table->timestamps();

            $table->unique(['name', 'guard_name'], 'uq_roles_name_guard');
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type', 100);
            $table->unsignedBigInteger('model_id');

            $table->foreign('permission_id', 'fk_model_permissions_permission')
                ->references('id')->on('permissions')->cascadeOnDelete();
            $table->primary(['permission_id', 'model_id', 'model_type'], 'pk_model_has_permissions');
            $table->index(['model_id', 'model_type'], 'idx_model_permissions_model');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type', 100);
            $table->unsignedBigInteger('model_id');

            $table->foreign('role_id', 'fk_model_roles_role')
                ->references('id')->on('roles')->restrictOnDelete();
            $table->primary(['role_id', 'model_id', 'model_type'], 'pk_model_has_roles');
            $table->index(['model_id', 'model_type'], 'idx_model_roles_model');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');

            $table->foreign('permission_id', 'fk_role_permissions_permission')
                ->references('id')->on('permissions')->cascadeOnDelete();
            $table->foreign('role_id', 'fk_role_permissions_role')
                ->references('id')->on('roles')->cascadeOnDelete();
            $table->primary(['permission_id', 'role_id'], 'pk_role_has_permissions');
            $table->index('role_id', 'idx_role_permissions_role');
        });

        app('cache')
            ->store(config('permission.cache.store') !== 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
    }
};
