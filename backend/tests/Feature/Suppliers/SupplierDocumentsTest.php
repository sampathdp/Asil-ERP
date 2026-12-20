<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Files\Enums\FileCategory;
use App\Modules\Identity\Models\User;
use App\Modules\Suppliers\Models\SupplierDocument;
use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;

class SupplierDocumentsTest extends SupplierTestCase
{
    /**
     * @return array{0: User, 1: string}
     */
    private function supplierWithAdmin(): array
    {
        $admin = $this->supplierAdmin();

        return [$admin, $this->register($admin)];
    }

    #[Test]
    public function an_uploaded_file_is_attached_listed_and_audited(): void
    {
        [$admin, $id] = $this->supplierWithAdmin();
        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);

        $document = $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/documents", [
            'file_id' => $file->ulid, 'document_type' => 'agreement', 'title' => 'Supply agreement 2027', 'expires_on' => '2027-12-31',
        ])->assertCreated()
            ->assertJsonPath('data.document_type', 'agreement')
            ->assertJsonPath('data.file_name', 'document.pdf')
            ->assertJsonPath('data.attached_by.id', $admin->ulid)
            ->assertJsonMissingPath('data.path')
            ->json('data');

        // The link points at the supplier route, never at storage.
        $this->assertSame("/api/v1/suppliers/{$id}/documents/{$document['id']}/download", $document['download_url']);
        $this->getJson("/api/v1/suppliers/{$id}/documents")->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_document.attached', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function only_supplier_documents_uploaded_by_the_actor_in_the_same_organization_can_be_attached(): void
    {
        [$admin, $id] = $this->supplierWithAdmin();
        $this->actingAs($admin);

        $wrongCategory = $this->fileRecord($admin, FileCategory::General);
        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $wrongCategory->ulid, 'document_type' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors(['file_id']);

        $someoneElses = $this->fileRecord($this->userWithPermissions([P::VIEW]), FileCategory::SupplierDocument);
        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $someoneElses->ulid, 'document_type' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors(['file_id']);

        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => (string) Str::ulid(), 'document_type' => 'other'])
            ->assertStatus(422);
        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => 'x', 'document_type' => 'invoice'])
            ->assertStatus(422)->assertJsonValidationErrors(['file_id', 'document_type']);

        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);
        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $file->ulid, 'document_type' => 'other'])->assertCreated();
        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $file->ulid, 'document_type' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors(['file_id']);
    }

    #[Test]
    public function the_file_category_is_sensitive_so_the_generic_file_route_stays_closed(): void
    {
        $admin = $this->supplierAdmin();
        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);
        $this->assertTrue($file->is_sensitive);
        $this->assertTrue(FileCategory::SupplierDocument->isSensitive());
    }

    #[Test]
    public function documents_download_through_the_supplier_route_with_permission_and_are_logged(): void
    {
        Storage::fake('local');
        [$admin, $id] = $this->supplierWithAdmin();
        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);
        Storage::disk('local')->put($file->path, '%PDF-1.4 test');
        $documentId = $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $file->ulid, 'document_type' => 'price_list'])->json('data.id');

        $this->actingAs($admin)->get("/api/v1/suppliers/{$id}/documents/{$documentId}/download")
            ->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseHas('activity_events', ['event' => 'supplier_document.downloaded']);

        // No files.view_sensitive needed, but suppliers.view_documents is.
        $reader = $this->userWithPermissions([P::VIEW, P::VIEW_DOCUMENTS]);
        $this->actingAs($reader)->get("/api/v1/suppliers/{$id}/documents/{$documentId}/download")->assertOk();
        $this->actingAs($this->userWithPermissions([P::VIEW]))->get("/api/v1/suppliers/{$id}/documents/{$documentId}/download")->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW]))->getJson("/api/v1/suppliers/{$id}/documents")->assertForbidden();
    }

    #[Test]
    public function bank_confirmation_documents_need_the_bank_details_permission(): void
    {
        Storage::fake('local');
        [$admin, $id] = $this->supplierWithAdmin();
        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);
        Storage::disk('local')->put($file->path, '%PDF-1.4 bank');
        $documentId = $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $file->ulid, 'document_type' => 'bank_confirmation'])->json('data.id');

        $reader = $this->userWithPermissions([P::VIEW, P::VIEW_DOCUMENTS]);
        $this->actingAs($reader)->getJson("/api/v1/suppliers/{$id}/documents")->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($reader)->get("/api/v1/suppliers/{$id}/documents/{$documentId}/download")->assertNotFound();
        $this->actingAs($admin)->getJson("/api/v1/suppliers/{$id}/documents")->assertJsonCount(1, 'data');
        $this->actingAs($admin)->get("/api/v1/suppliers/{$id}/documents/{$documentId}/download")->assertOk();
    }

    #[Test]
    public function removing_a_document_needs_a_reason_keeps_the_history_and_blocks_the_download(): void
    {
        Storage::fake('local');
        [$admin, $id] = $this->supplierWithAdmin();
        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);
        Storage::disk('local')->put($file->path, '%PDF-1.4 x');
        $this->actingAs($admin);
        $documentId = $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $file->ulid, 'document_type' => 'tax_registration'])->json('data.id');

        $this->postJson("/api/v1/suppliers/{$id}/documents/{$documentId}/remove", [])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->postJson("/api/v1/suppliers/{$id}/documents/{$documentId}/remove", ['reason' => 'Uploaded in error'])
            ->assertOk()->assertJsonPath('data.is_removed', true)->assertJsonPath('data.removal_reason', 'Uploaded in error');

        $this->getJson("/api/v1/suppliers/{$id}/documents")->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/suppliers/{$id}/documents?include_removed=1")->assertJsonCount(1, 'data');
        $this->get("/api/v1/suppliers/{$id}/documents/{$documentId}/download")->assertNotFound();
        $this->postJson("/api/v1/suppliers/{$id}/documents/{$documentId}/remove", ['reason' => 'Again'])->assertStatus(422)->assertJsonPath('code', 'DOCUMENT_ALREADY_REMOVED');
        $this->assertDatabaseHas('supplier_documents', ['ulid' => $documentId, 'removed_by' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_document.removed', 'auditable_ulid' => $id]);

        // The same file can be attached again after removal.
        $this->postJson("/api/v1/suppliers/{$id}/documents", ['file_id' => $file->ulid, 'document_type' => 'tax_registration'])->assertCreated();
        $this->assertSame(2, SupplierDocument::query()->count());
    }

    #[Test]
    public function documents_are_isolated_by_supplier_and_organization_and_permission(): void
    {
        [$admin, $one] = $this->supplierWithAdmin();
        $two = $this->register($admin, ['name' => 'Two', 'business_registration_number' => null]);
        $file = $this->fileRecord($admin, FileCategory::SupplierDocument);
        $this->actingAs($admin);
        $documentId = $this->postJson("/api/v1/suppliers/{$one}/documents", ['file_id' => $file->ulid, 'document_type' => 'other'])->json('data.id');

        $this->get("/api/v1/suppliers/{$two}/documents/{$documentId}/download")->assertNotFound();
        $this->postJson("/api/v1/suppliers/{$two}/documents/{$documentId}/remove", ['reason' => 'Hijack'])->assertNotFound();

        $foreign = $this->foreignSupplier($this->otherOrganization());
        $this->getJson("/api/v1/suppliers/{$foreign->ulid}/documents")->assertNotFound();
        $this->postJson("/api/v1/suppliers/{$foreign->ulid}/documents", ['file_id' => $file->ulid, 'document_type' => 'other'])->assertNotFound();

        $this->actingAs($this->userWithPermissions([P::VIEW, P::VIEW_DOCUMENTS]))
            ->postJson("/api/v1/suppliers/{$one}/documents", ['file_id' => $file->ulid, 'document_type' => 'other'])->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW, P::VIEW_DOCUMENTS]))
            ->postJson("/api/v1/suppliers/{$one}/documents/{$documentId}/remove", ['reason' => 'Nope'])->assertForbidden();
    }
}
