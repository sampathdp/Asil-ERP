<?php

namespace Tests\Feature\SalesRepresentatives;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\FilePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\SalesRepresentatives\SalesRepresentativePermissions as P;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SalesRepresentativeTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Nimal Perera',
            'nic_number' => '901234567v',
            'phone' => '+94 77 123 4567',
            'email' => 'nimal@example.lk',
            'address_line1' => '12 Temple Road',
            'city' => 'Kandy',
            'district' => 'Kandy',
        ], $overrides);
    }

    private function register(User $actor, array $overrides = []): string
    {
        return $this->actingAs($actor)
            ->postJson('/api/v1/sales-representatives', $this->payload($overrides))
            ->assertCreated()
            ->json('data.id');
    }

    #[Test]
    public function a_representative_is_registered_with_a_generated_code_and_waits_for_approval(): void
    {
        $actor = $this->userWithPermissions([P::CREATE, P::VIEW]);
        $nicFile = $this->fileRecord($actor);

        $response = $this->actingAs($actor)->postJson('/api/v1/sales-representatives', $this->payload([
            'nic_document_id' => $nicFile->ulid,
        ]))->assertCreated()
            ->assertJsonPath('data.code', 'REP-001')
            ->assertJsonPath('data.nic_number', '901234567V')
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.nic_document.id', $nicFile->ulid)
            ->assertJsonMissingPath('data.nic_document.path');

        $this->assertDatabaseHas('audit_logs', ['event' => 'sales_rep.registered', 'auditable_ulid' => $response->json('data.id')]);

        $this->postJson('/api/v1/sales-representatives', $this->payload(['nic_number' => '199012345678']))
            ->assertCreated()->assertJsonPath('data.code', 'REP-002');
    }

    #[Test]
    public function registration_is_validated(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/sales-representatives', ['nic_number' => '12345', 'email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['name', 'nic_number', 'phone', 'address_line1', 'email']);
    }

    #[Test]
    public function a_nic_number_can_only_be_registered_once(): void
    {
        $actor = $this->userWithPermissions([P::CREATE]);
        $this->register($actor);

        $this->postJson('/api/v1/sales-representatives', $this->payload(['nic_number' => '901234567V', 'name' => 'Other']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('nic_number');
    }

    #[Test]
    public function permissions_are_enforced(): void
    {
        $this->postJson('/api/v1/sales-representatives', $this->payload())->assertStatus(401);

        $this->actingAs($this->userWithRole(SystemRole::Cashier))
            ->postJson('/api/v1/sales-representatives', $this->payload())->assertStatus(403);
        $this->getJson('/api/v1/sales-representatives')->assertStatus(403);

        $id = $this->register($this->userWithPermissions([P::CREATE]));

        // Creating does not imply approving.
        $this->postJson("/api/v1/sales-representatives/{$id}/approve")->assertStatus(403);
        $this->assertDatabaseHas('sales_representatives', ['ulid' => $id, 'status' => 'pending_approval']);
    }

    #[Test]
    public function the_approval_workflow_follows_the_allowed_transitions(): void
    {
        $id = $this->register($this->userWithPermissions([P::CREATE]));
        $approver = $this->userWithPermissions([P::VIEW, P::APPROVE, P::CHANGE_STATUS, P::UPDATE]);
        $this->actingAs($approver);

        // "activate" cannot be used to skip approval.
        $this->postJson("/api/v1/sales-representatives/{$id}/activate")
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

        $this->postJson("/api/v1/sales-representatives/{$id}/reject", [])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/sales-representatives/{$id}/reject", ['reason' => 'NIC copy unreadable'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.status_reason', 'NIC copy unreadable');

        $this->postJson("/api/v1/sales-representatives/{$id}/approve")
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

        $this->postJson("/api/v1/sales-representatives/{$id}/resubmit")
            ->assertOk()->assertJsonPath('data.status', 'pending_approval');

        $this->postJson("/api/v1/sales-representatives/{$id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.approved_by.id', $approver->ulid);

        $this->postJson("/api/v1/sales-representatives/{$id}/deactivate", ['reason' => 'Left the company'])
            ->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson("/api/v1/sales-representatives/{$id}/activate")
            ->assertOk()->assertJsonPath('data.status', 'active');

        foreach (['registered', 'rejected', 'resubmitted', 'approved', 'deactivated', 'activated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => "sales_rep.{$event}", 'auditable_ulid' => $id]);
        }

        $history = $this->getJson("/api/v1/sales-representatives/{$id}/history")
            ->assertOk()
            ->assertJsonPath('data.0.event', 'sales_rep.activated')
            ->assertJsonMissingPath('data.0.ip_address');
        $this->assertSame(6, $history->json('meta.pagination.total'));
        $rejected = collect($history->json('data'))->firstWhere('event', 'sales_rep.rejected');
        $this->assertSame('NIC copy unreadable', $rejected['metadata']['reason']);
    }

    #[Test]
    public function details_can_be_updated_and_changes_are_audited(): void
    {
        $actor = $this->userWithPermissions([P::CREATE, P::UPDATE]);
        $id = $this->register($actor);

        $this->putJson("/api/v1/sales-representatives/{$id}", $this->payload(['phone' => '0711111111']))
            ->assertOk()->assertJsonPath('data.phone', '0711111111');

        // Editing does not imply listing.
        $this->getJson('/api/v1/sales-representatives')->assertStatus(403);

        $this->assertDatabaseHas('audit_logs', ['event' => 'sales_rep.updated', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function a_login_account_can_be_linked_to_one_representative_only(): void
    {
        $actor = $this->userWithPermissions([P::CREATE, P::VIEW]);
        $account = $this->userWithRole(SystemRole::SalesRepresentative);

        $this->actingAs($actor)->postJson('/api/v1/sales-representatives', $this->payload(['user_id' => $account->ulid]))
            ->assertCreated()->assertJsonPath('data.user.id', $account->ulid);

        $this->postJson('/api/v1/sales-representatives', $this->payload(['nic_number' => '881234567X', 'user_id' => $account->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('user_id');

        $foreignUser = User::factory()->for(Organization::factory())->create();
        $this->postJson('/api/v1/sales-representatives', $this->payload(['nic_number' => '881234567X', 'user_id' => $foreignUser->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('user_id');
    }

    #[Test]
    public function the_nic_document_must_be_an_identity_document_uploaded_by_the_actor(): void
    {
        $actor = $this->userWithPermissions([P::CREATE]);
        $someoneElse = $this->userWithRole(SystemRole::Manager);

        $this->actingAs($actor)->postJson('/api/v1/sales-representatives', $this->payload([
            'nic_document_id' => $this->fileRecord($actor, FileCategory::BusinessRegistration)->ulid,
        ]))->assertStatus(422)->assertJsonValidationErrors('nic_document_id');

        $this->postJson('/api/v1/sales-representatives', $this->payload([
            'nic_document_id' => $this->fileRecord($someoneElse)->ulid,
        ]))->assertStatus(422)->assertJsonValidationErrors('nic_document_id');

        $this->assertDatabaseCount('sales_representatives', 0);
    }

    #[Test]
    public function viewing_a_representative_does_not_grant_access_to_the_nic_copy(): void
    {
        Storage::fake('local');
        $registrar = $this->userWithPermissions([P::CREATE]);
        $file = $this->fileRecord($registrar);
        Storage::disk('local')->put($file->path, '%PDF-1.4');
        $this->actingAs($registrar)->postJson('/api/v1/sales-representatives', $this->payload(['nic_document_id' => $file->ulid]))->assertCreated();

        $viewer = $this->userWithPermissions([P::VIEW, FilePermissions::VIEW]);
        $this->actingAs($viewer)->getJson("/api/v1/files/{$file->ulid}/download")->assertStatus(403);

        $trusted = $this->userWithPermissions([P::VIEW, FilePermissions::VIEW, FilePermissions::VIEW_SENSITIVE]);
        $this->actingAs($trusted)->get("/api/v1/files/{$file->ulid}/download")->assertOk();
        $this->assertDatabaseHas('activity_events', ['event' => 'file.downloaded', 'subject_id' => $file->id]);
    }

    #[Test]
    public function representatives_can_be_searched_and_filtered(): void
    {
        $actor = $this->userWithPermissions([P::CREATE, P::VIEW, P::APPROVE]);
        $nimal = $this->register($actor);
        $this->register($actor, ['name' => 'Kamal Silva', 'nic_number' => '199112345678', 'district' => 'Galle']);
        $this->postJson("/api/v1/sales-representatives/{$nimal}/approve")->assertOk();

        $this->getJson('/api/v1/sales-representatives?search=kamal')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Kamal Silva');
        $this->getJson('/api/v1/sales-representatives?filter[status]=active')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $nimal);
        $this->getJson('/api/v1/sales-representatives?filter[district]=Galle&sort=-code')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.pagination.total', 1);
        $this->getJson('/api/v1/sales-representatives?filter[unknown]=x')->assertStatus(422);
    }

    #[Test]
    public function representatives_of_another_organization_are_not_found(): void
    {
        $foreignOrg = Organization::factory()->create();
        $foreign = new SalesRepresentative($this->payload());
        $foreign->forceFill([
            'organization_id' => $foreignOrg->id,
            'code' => 'REP-999',
            'status' => ApprovalStatus::PendingApproval,
        ])->save();

        $this->actingAs($this->userWithRole(SystemRole::SuperAdmin))
            ->getJson("/api/v1/sales-representatives/{$foreign->ulid}")
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->postJson("/api/v1/sales-representatives/{$foreign->ulid}/approve")->assertStatus(404);
    }

    #[Test]
    public function a_failed_registration_rolls_back_completely(): void
    {
        DocumentSequence::query()
            ->where('organization_id', $this->organization()->id)
            ->where('document_type', DocumentType::SalesRepReference)
            ->update(['is_active' => false]);

        $actor = $this->userWithPermissions([P::CREATE]);
        $this->actingAs($actor)->postJson('/api/v1/sales-representatives', $this->payload())
            ->assertStatus(422)->assertJsonPath('code', 'SEQUENCE_NOT_CONFIGURED');

        $this->assertDatabaseCount('sales_representatives', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'sales_rep.registered']);
    }
}
