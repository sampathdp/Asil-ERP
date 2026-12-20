<?php

namespace App\Modules\Imports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Imports\Actions\ManageImportDocuments;
use App\Modules\Imports\Enums\ImportDocumentType;
use App\Modules\Imports\Http\Controllers\Concerns\ResolvesImportRecords;
use App\Modules\Imports\Http\Resources\AttachmentResource;
use App\Modules\Imports\Models\ImportAttachment;
use App\Modules\Imports\Models\ImportShipment;
use App\Modules\Imports\Models\ImportShipmentCost;
use App\Modules\Shared\Http\Requests\ReasonRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Shipment documents. Files stay in the Files module's private storage and are
 * reached only through these authorised, logged endpoints (upload first with
 * POST /files, category import_document).
 */
class DocumentController extends Controller
{
    use ResolvesImportRecords;

    public function index(Request $request, ImportShipment $shipment): AnonymousResourceCollection
    {
        Gate::authorize('view', $shipment);

        $query = $shipment->attachments()->with(['file', 'cost', 'attacher:id,ulid,name'])->orderByDesc('id');
        if (! $request->boolean('include_removed')) {
            $query->whereNull('removed_at');
        }

        return AttachmentResource::collection($query->get());
    }

    public function store(Request $request, ImportShipment $shipment, ManageImportDocuments $action): AttachmentResource
    {
        Gate::authorize('manageDocuments', $shipment);
        $data = $request->validate([
            'file_id' => ['required', 'string', 'size:26'],
            'document_type' => ['required', Rule::enum(ImportDocumentType::class)],
            'cost_id' => ['nullable', 'string', 'size:26'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $cost = null;
        if (! empty($data['cost_id'])) {
            $cost = ImportShipmentCost::query()->where('import_shipment_id', $shipment->id)->where('ulid', $data['cost_id'])->first()
                ?? throw ValidationException::withMessages(['cost_id' => 'The selected charge is not on this shipment.']);
        }

        $attachment = $action->attach($this->actor($request), $shipment, $cost, $data['file_id'], ImportDocumentType::from($data['document_type']), $data['notes'] ?? null);

        return AttachmentResource::make($attachment->load(['file', 'cost', 'attacher:id,ulid,name']))->withMessage('Document attached.');
    }

    public function remove(ReasonRequest $request, ImportShipment $shipment, ImportAttachment $attachment, ManageImportDocuments $action): AttachmentResource
    {
        Gate::authorize('manageDocuments', $shipment);

        return AttachmentResource::make($action->remove($this->actor($request), $attachment, $request->reason())->load(['file', 'cost', 'attacher:id,ulid,name']))->withMessage('Document removed.');
    }

    public function download(Request $request, ImportShipment $shipment, ImportAttachment $attachment, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('view', $shipment);
        abort_if($attachment->removed_at !== null, 404);

        $file = $attachment->file;
        $audit->activity('import_document.downloaded', $attachment, ['shipment' => $shipment->ulid, 'file' => $file->ulid, 'document_type' => $attachment->document_type->value]);

        return Storage::disk($file->disk)->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
