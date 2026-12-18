<?php

namespace Tests\Feature\Files;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Files\Models\FileRecord;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FileStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * A real temporary file (not UploadedFile::fake(), whose MIME type is derived
     * from the extension) so the content-sniffing path is exercised.
     */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pdf(string $name = 'nic copy.pdf'): UploadedFile
    {
        return $this->upload($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
    }

    #[Test]
    public function a_file_is_stored_privately_with_a_generated_path(): void
    {
        $user = $this->userWithRole(SystemRole::Manager);

        $response = $this->actingAs($user)->post('/api/v1/files', [
            'category' => 'identity_document',
            'file' => $this->pdf('../../etc/passwd nic.pdf'),
        ])->assertCreated()
            ->assertJsonPath('data.mime_type', 'application/pdf')
            ->assertJsonPath('data.is_sensitive', true)
            ->assertJsonMissingPath('data.path')
            ->assertJsonMissingPath('data.disk');

        $record = FileRecord::query()->where('ulid', $response->json('data.id'))->firstOrFail();
        $this->assertMatchesRegularExpression('#^identity_document/\d{4}/\d{2}/[0-9a-z]{26}\.pdf$#', $record->path);
        $this->assertStringNotContainsString('/', $record->original_name);
        Storage::disk('local')->assertExists($record->path);
        $this->assertDatabaseHas('audit_logs', ['event' => 'file.uploaded', 'auditable_id' => $record->id]);
    }

    #[Test]
    public function a_script_disguised_as_an_image_is_rejected(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Manager));

        $this->post('/api/v1/files', [
            'category' => 'general',
            'file' => $this->upload('photo.jpg', "<?php system(\$_GET['c']); ?>"),
        ])->assertStatus(422)->assertJsonValidationErrors('file');

        $this->assertSame(0, FileRecord::query()->count());
    }

    #[Test]
    public function oversized_files_are_rejected(): void
    {
        config(['erp.files.max_size_kb' => 1]);
        $this->actingAs($this->userWithRole(SystemRole::Manager));

        $this->post('/api/v1/files', [
            'category' => 'general',
            'file' => $this->upload('big.pdf', "%PDF-1.4\n".str_repeat('x', 4096)),
        ])->assertStatus(422)->assertJsonValidationErrors('file');
    }

    #[Test]
    public function sensitive_files_need_the_sensitive_permission_and_downloads_are_logged(): void
    {
        $uploader = $this->userWithRole(SystemRole::Manager);
        $id = $this->actingAs($uploader)->post('/api/v1/files', [
            'category' => 'payment_slip',
            'file' => $this->pdf('slip.pdf'),
        ])->assertCreated()->json('data.id');

        // Cashier has files.view but not files.view_sensitive.
        $this->actingAs($this->userWithRole(SystemRole::Cashier))
            ->get("/api/v1/files/{$id}/download")
            ->assertStatus(403);

        $this->actingAs($this->userWithRole(SystemRole::Admin))
            ->get("/api/v1/files/{$id}/download")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('slip.pdf');

        $this->assertDatabaseHas('activity_events', ['event' => 'file.downloaded']);
    }

    #[Test]
    public function uploading_requires_permission(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::BusinessPartner))
            ->post('/api/v1/files', ['category' => 'general', 'file' => $this->pdf()])
            ->assertStatus(403);
    }
}
