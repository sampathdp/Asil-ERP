<?php

namespace Tests;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\AccessControl\Models\Role;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\Models\FileRecord;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use Database\Seeders\FoundationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** The test DB is migrated and seeded with reference data once; each test runs in a rolled-back transaction. */
    protected bool $seed = true;

    protected string $seeder = FoundationSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();

        // Optional frozen clock (UTC) to exercise the UTC/Asia/Colombo date boundary,
        // e.g. TEST_NOW="2026-12-20 20:00:00" (already the 21st in Colombo).
        if (($frozen = getenv('TEST_NOW')) !== false && $frozen !== '') {
            \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse($frozen, 'UTC'));
        }

        // Requests look like they come from the SPA so Sanctum treats them as stateful.
        $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/',
            'Accept' => 'application/json',
        ]);
    }

    protected function organization(): Organization
    {
        return Organization::query()->where('code', config('erp.seed.organization_code'))->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function userWithRole(SystemRole|string $role, array $attributes = []): User
    {
        $user = User::factory()->for($this->organization())->create($attributes);
        $user->assignRole($role instanceof SystemRole ? $role->value : $role);

        // Reload so every column is present (strict mode rejects unloaded attributes).
        return $user->fresh();
    }

    /**
     * A user holding exactly the given permissions (through a dedicated role).
     *
     * @param  list<string>  $permissions
     * @param  array<string, mixed>  $attributes
     */
    protected function userWithPermissions(array $permissions, array $attributes = []): User
    {
        $role = Role::query()->create([
            'name' => 'test_'.Str::lower(Str::random(8)),
            'display_name' => 'Test '.Str::random(6),
            'guard_name' => 'web',
        ]);
        $role->syncPermissions($permissions);

        return $this->userWithRole($role->name, $attributes);
    }

    /**
     * A stored-file record (metadata only) uploaded by the given user.
     */
    protected function fileRecord(User $uploader, FileCategory $category = FileCategory::IdentityDocument): FileRecord
    {
        $ulid = (string) Str::ulid();

        return FileRecord::query()->create([
            'organization_id' => $uploader->organization_id,
            'category' => $category,
            'is_sensitive' => $category->isSensitive(),
            'disk' => 'local',
            'path' => $category->value.'/2026/12/'.strtolower($ulid).'.pdf',
            'original_name' => 'document.pdf',
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'size_bytes' => 100,
            'checksum_sha256' => str_repeat('a', 64),
            'uploaded_by' => $uploader->id,
        ]);
    }

    /**
     * A sales representative row created directly (bypassing the workflow).
     */
    protected function salesRepresentative(ApprovalStatus $status = ApprovalStatus::Active, ?Organization $organization = null): SalesRepresentative
    {
        $rep = new SalesRepresentative([
            'name' => 'Rep '.Str::random(5),
            'nic_number' => (string) random_int(100000000000, 999999999999),
            'phone' => '0771234567',
            'address_line1' => 'Main Street',
        ]);
        $rep->forceFill([
            'organization_id' => ($organization ?? $this->organization())->id,
            'code' => 'REP-T'.Str::upper(Str::random(6)),
            'status' => $status,
        ])->save();

        return $rep->fresh();
    }
}
