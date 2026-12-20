<?php

namespace App\Modules\Suppliers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Suppliers\Actions\ManageSupplierDocuments;
use App\Modules\Suppliers\Enums\SupplierDocumentType;
use App\Modules\Suppliers\Http\Requests\AttachSupplierDocumentRequest;
use App\Modules\Suppliers\Http\Requests\SupplierReasonRequest;
use App\Modules\Suppliers\Http\Resources\SupplierDocumentResource;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\Models\SupplierDocument;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Supplier documents. Files live in the Files module's private storage; the
 * supplier-scoped routes here are the way to reach them, authorised by
 * suppliers.view_documents (bank confirmations also need
 * suppliers.view_bank_details) and logged on every download.
 */
class SupplierDocumentController extends Controller
{
    /**
     * List the supplier's documents (removed ones only with ?include_removed=1).
     */
    public function index(Request $request, Supplier $supplier): AnonymousResourceCollection
    {
        Gate::authorize('viewDocuments', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();

        $query = $supplier->documents()->with(['file', 'attacher:id,ulid,name'])->orderByDesc('created_at')->orderByDesc('id');
        if (! $request->boolean('include_removed')) {
            $query->whereNull('removed_at');
        }
        if (! $user->can(P::VIEW_BANK_DETAILS)) {
            $query->where('document_type', '!=', SupplierDocumentType::BankConfirmation);
        }

        return SupplierDocumentResource::collection($this->withSupplierId($query->get(), $supplier));
    }

    /**
     * Attach an uploaded file (upload it first with POST /files, category supplier_document).
     */
    public function store(AttachSupplierDocumentRequest $request, Supplier $supplier, ManageSupplierDocuments $action): SupplierDocumentResource
    {
        Gate::authorize('manageDocuments', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $document = $action->attach(
            $user, $supplier, (string) $request->validated('file_id'),
            SupplierDocumentType::from((string) $request->validated('document_type')),
            $request->validated('title'), $request->validated('notes'), $request->validated('expires_on'),
        );
        $document->load(['file', 'attacher:id,ulid,name']);
        $document->setAttribute('supplier_ulid', $supplier->ulid);

        return SupplierDocumentResource::make($document)->withMessage('Document attached.');
    }

    /**
     * Remove a document from the supplier (reason required). The upload history stays on record.
     */
    public function remove(SupplierReasonRequest $request, Supplier $supplier, SupplierDocument $document, ManageSupplierDocuments $action): SupplierDocumentResource
    {
        Gate::authorize('manageDocuments', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();
        $document = $action->remove($user, $document, $request->reason());
        $document->load(['file', 'attacher:id,ulid,name']);
        $document->setAttribute('supplier_ulid', $supplier->ulid);

        return SupplierDocumentResource::make($document)->withMessage('Document removed.');
    }

    /**
     * Download a document through the API (authorised and logged).
     */
    public function download(Request $request, Supplier $supplier, SupplierDocument $document, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('viewDocuments', $supplier);

        /** @var OrganizationMember $user */
        $user = $request->user();
        if ($document->isRemoved() || ($document->document_type === SupplierDocumentType::BankConfirmation && ! $user->can(P::VIEW_BANK_DETAILS))) {
            // Same answer as a document that does not exist.
            abort(404);
        }

        $file = $document->file;
        $audit->activity('supplier_document.downloaded', $document, [
            'supplier' => $supplier->ulid,
            'document_type' => $document->document_type->value,
            'file' => $file->ulid,
        ]);

        return Storage::disk($file->disk)->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param  Collection<int, SupplierDocument>  $documents
     * @return Collection<int, SupplierDocument>
     */
    private function withSupplierId($documents, Supplier $supplier)
    {
        foreach ($documents as $document) {
            $document->setAttribute('supplier_ulid', $supplier->ulid);
        }

        return $documents;
    }
}
