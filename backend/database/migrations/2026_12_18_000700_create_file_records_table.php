<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Files module: metadata of privately stored uploads.
 *
 * Files live on a private disk and are only reachable through an authorised
 * download endpoint. Access metadata (category + is_sensitive) is held on the
 * record itself; downloads are logged in activity_events. Business modules link
 * files through their own pivot tables (e.g. shop_documents) with real foreign
 * keys, instead of a polymorphic attachable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_records', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')
                ->constrained('organizations', 'id', 'fk_file_records_organization')
                ->restrictOnDelete();
            $table->string('category', 50);
            $table->boolean('is_sensitive')->default(true);
            $table->string('disk', 30);
            $table->string('path', 255)->unique();
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->string('extension', 10);
            $table->unsignedBigInteger('size_bytes');
            $table->char('checksum_sha256', 64);
            $table->foreignId('uploaded_by')
                ->constrained('users', 'id', 'fk_file_records_uploaded_by')
                ->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'category', 'created_at'], 'idx_files_org_category_time');
            $table->index(['uploaded_by', 'created_at'], 'idx_files_uploader_time');
            $table->index('checksum_sha256', 'idx_files_checksum');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_records');
    }
};
