<?php

namespace App\Modules\Files\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Files\Actions\StoreUploadedFile;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Http\Resources\FileRecordResource;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Shared\Contracts\OrganizationMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileController extends Controller
{
    /**
     * Upload a file to private storage (multipart/form-data: file, category).
     */
    public function store(Request $request, StoreUploadedFile $action): FileRecordResource
    {
        Gate::authorize('create', FileRecord::class);

        /** @var array<string, string> $allowed */
        $allowed = config('erp.files.allowed_mime_types');

        $validated = $request->validate([
            'category' => ['required', Rule::enum(FileCategory::class)],
            'file' => [
                'required',
                File::types(array_values(array_unique([...array_values($allowed), 'jpeg'])))
                    ->max((int) config('erp.files.max_size_kb')),
                // Content-sniffed MIME check (not the client-supplied type).
                'mimetypes:'.implode(',', array_keys($allowed)),
            ],
        ]);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $record = $action->handle($user, $request->file('file'), FileCategory::from($validated['category']));

        return FileRecordResource::make($record)->withMessage('File uploaded.');
    }

    /**
     * File metadata.
     */
    public function show(FileRecord $file): FileRecordResource
    {
        Gate::authorize('view', $file);

        return FileRecordResource::make($file);
    }

    /**
     * Download through the API (authorised and logged). Files are never served
     * from a public URL.
     */
    public function download(FileRecord $file, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('view', $file);

        $audit->activity('file.downloaded', $file, [
            'category' => $file->category->value,
            'is_sensitive' => $file->is_sensitive,
        ]);

        return Storage::disk($file->disk)->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
