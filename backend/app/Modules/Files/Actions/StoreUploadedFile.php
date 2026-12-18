<?php

namespace App\Modules\Files\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stores an upload on the private disk.
 *
 * - The MIME type is detected from file content (finfo), not trusted from the
 *   client; the stored extension is derived from that detected type.
 * - The storage path is generated (category/yyyy/mm/<ulid>.<ext>); no part of
 *   the client file name is used in the path, so path traversal is impossible.
 * - The original file name is kept only as sanitised display metadata.
 */
final class StoreUploadedFile
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(OrganizationMember $actor, UploadedFile $file, FileCategory $category): FileRecord
    {
        /** @var array<string, string> $allowed */
        $allowed = config('erp.files.allowed_mime_types');
        $mime = (string) $file->getMimeType();

        if (! isset($allowed[$mime])) {
            throw new BusinessRuleViolation('This file type is not allowed.', 'FILE_TYPE_NOT_ALLOWED', ['file' => ['Allowed types: PDF, JPG, PNG, WEBP.']]);
        }

        $disk = (string) config('erp.files.disk');
        $ulid = (string) Str::ulid();
        $directory = $category->value.'/'.now()->format('Y/m');
        $filename = strtolower($ulid).'.'.$allowed[$mime];

        $path = Storage::disk($disk)->putFileAs($directory, $file, $filename);
        if ($path === false) {
            throw new BusinessRuleViolation('The file could not be stored.', 'FILE_STORAGE_FAILED', status: 500);
        }

        try {
            return DB::transaction(function () use ($actor, $file, $category, $disk, $path, $mime, $allowed): FileRecord {
                $record = FileRecord::query()->create([
                    'organization_id' => $actor->organizationId(),
                    'category' => $category,
                    'is_sensitive' => $category->isSensitive(),
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $this->safeName($file->getClientOriginalName(), $allowed[$mime]),
                    'mime_type' => $mime,
                    'extension' => $allowed[$mime],
                    'size_bytes' => (int) $file->getSize(),
                    'checksum_sha256' => (string) hash_file('sha256', (string) $file->getRealPath()),
                    'uploaded_by' => (int) $actor->getAuthIdentifier(),
                ]);

                $this->audit->record('file.uploaded', 'files', $record, [], [
                    'category' => $category->value,
                    'original_name' => $record->original_name,
                    'size_bytes' => $record->size_bytes,
                ]);

                return $record;
            });
        } catch (Throwable $exception) {
            // Do not leave orphaned files when the metadata could not be saved.
            Storage::disk($disk)->delete($path);

            throw $exception;
        }
    }

    private function safeName(string $clientName, string $extension): string
    {
        $base = pathinfo($clientName, PATHINFO_FILENAME);
        $base = preg_replace('/[^\pL\pN\s\-_.()]/u', '', $base) ?? '';
        $base = trim(mb_substr($base, 0, 150));

        return ($base === '' ? 'document' : $base).'.'.$extension;
    }
}
