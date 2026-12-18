<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organization module: the company and its physical branches.
 *
 * The first deployment serves a single company. The organization table exists so
 * that branches, settings and document sequences hang off an explicit owner and a
 * second company can be added later without a schema rewrite. It is NOT a
 * multi-tenant isolation layer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('legal_name', 200)->nullable();
            $table->string('registration_number', 50)->nullable();
            $table->string('tax_identification_number', 50)->nullable();
            $table->char('base_currency', 3)->default('LKR');
            $table->string('timezone', 64)->default('Asia/Colombo');
            $table->string('email', 191)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('address_line1', 191)->nullable();
            $table->string('address_line2', 191)->nullable();
            $table->string('city', 100)->nullable();
            $table->char('country_code', 2)->default('LK');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_branches_organization')
                ->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('type', 30);
            $table->string('email', 191)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('address_line1', 191)->nullable();
            $table->string('address_line2', 191)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uq_branches_org_code');
            // Branch pickers list active branches of the organization ordered by name.
            $table->index(['organization_id', 'is_active', 'name'], 'idx_branches_org_active_name');
        });

        Schema::create('organization_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_org_settings_organization')
                ->cascadeOnDelete();
            $table->string('key', 100);
            $table->json('value');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'key'], 'uq_org_settings_org_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_settings');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('organizations');
    }
};
