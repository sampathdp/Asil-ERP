<?php

namespace Tests\Feature\Customers;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Customers\CustomerPermissions as P;
use App\Modules\Customers\Models\Customer;
use App\Modules\Files\Enums\FileCategory;
use App\Modules\Files\FilePermissions;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Support\Amounts;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CustomerTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'shop_name' => 'Lanka Auto Parts',
            'owner_name' => 'Sunil Fernando',
            'br_number' => 'pv 12345',
            'owner_nic_number' => '781234567v',
            'address_line1' => '45 Galle Road',
            'city' => 'Colombo',
            'district' => 'Colombo',
            'latitude' => '6.9270786',
            'longitude' => '79.8612430',
            'phone' => '0112345678',
            'whatsapp_number' => '0771234567',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function register(User $actor, array $overrides = []): string
    {
        return $this->actingAs($actor)->postJson('/api/v1/customers', $this->payload($overrides))
            ->assertCreated()->json('data.id');
    }

    private function approved(User $actor, array $overrides = []): string
    {
        $id = $this->register($actor, $overrides);
        $this->actingAs($this->userWithPermissions([P::APPROVE]))->postJson("/api/v1/customers/{$id}/approve")->assertOk();

        return $id;
    }

    #[Test]
    public function a_customer_is_registered_with_code_credit_terms_and_initial_assignment(): void
    {
        $actor = $this->userWithPermissions([P::CREATE, P::VIEW]);
        $rep = $this->salesRepresentative();
        $br = $this->fileRecord($actor, FileCategory::BusinessRegistration);
        $nic = $this->fileRecord($actor, FileCategory::IdentityDocument);

        $id = $this->actingAs($actor)->postJson('/api/v1/customers', $this->payload([
            'sales_representative_id' => $rep->ulid,
            'credit_limit' => '250000.50',
            'credit_period_days' => 45,
            'br_document_id' => $br->ulid,
            'owner_nic_document_id' => $nic->ulid,
        ]))->assertCreated()
            ->assertJsonPath('data.code', 'SHP-00001')
            ->assertJsonPath('data.status', 'pending_approval')
            ->assertJsonPath('data.br_number', 'PV 12345')
            ->assertJsonPath('data.owner_nic_number', '781234567V')
            ->assertJsonPath('data.credit_limit', ['amount' => '250000.5000', 'currency' => 'LKR'])
            ->assertJsonPath('data.credit_period_days', 45)
            ->assertJsonPath('data.latitude', '6.9270786')
            ->assertJsonPath('data.sales_representative.id', $rep->ulid)
            ->assertJsonPath('data.br_document.id', $br->ulid)
            ->json('data.id');

        $this->assertDatabaseHas('customers', ['ulid' => $id, 'credit_limit' => '250000.5000']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'customer.registered', 'auditable_ulid' => $id]);
        $this->getJson("/api/v1/customers/{$id}/assignments")
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.from', null)
            ->assertJsonPath('data.0.to.id', $rep->ulid);
    }

    #[Test]
    public function the_credit_period_defaults_to_the_organization_setting(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/customers', $this->payload(['br_number' => null]))
            ->assertCreated()
            ->assertJsonPath('data.credit_period_days', 30)
            ->assertJsonPath('data.credit_limit.amount', '0.0000')
            ->assertJsonPath('data.sales_representative', null);
    }

    #[Test]
    public function registration_is_validated(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/customers', [
                'owner_nic_number' => 'ABC',
                'credit_limit' => '-5',
                'latitude' => '6.9',
                'credit_period_days' => 900,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['shop_name', 'owner_name', 'address_line1', 'phone', 'owner_nic_number', 'credit_limit', 'longitude', 'credit_period_days']);

        $this->postJson('/api/v1/customers', $this->payload(['credit_limit' => '10.12345']))
            ->assertStatus(422)->assertJsonValidationErrors('credit_limit');
        $this->postJson('/api/v1/customers', $this->payload(['credit_limit' => 1500]))
            ->assertStatus(422)->assertJsonValidationErrors('credit_limit');
    }

    #[Test]
    public function br_numbers_are_unique(): void
    {
        $actor = $this->userWithPermissions([P::CREATE]);
        $this->register($actor);

        $this->postJson('/api/v1/customers', $this->payload(['br_number' => 'PV 12345 ', 'shop_name' => 'Copy']))
            ->assertStatus(422)->assertJsonValidationErrors('br_number');
    }

    #[Test]
    public function only_active_representatives_can_be_assigned(): void
    {
        $actor = $this->userWithPermissions([P::CREATE]);
        $pending = $this->salesRepresentative(ApprovalStatus::PendingApproval);
        $foreign = $this->salesRepresentative(ApprovalStatus::Active, Organization::factory()->create());

        $this->actingAs($actor)->postJson('/api/v1/customers', $this->payload(['sales_representative_id' => $pending->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('sales_representative_id');
        $this->postJson('/api/v1/customers', $this->payload(['sales_representative_id' => $foreign->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('sales_representative_id');
    }

    #[Test]
    public function permissions_are_enforced(): void
    {
        $this->getJson('/api/v1/customers')->assertStatus(401);

        $this->actingAs($this->userWithRole(SystemRole::SalesRepresentative))
            ->postJson('/api/v1/customers', $this->payload())->assertStatus(403);

        $id = $this->register($this->userWithPermissions([P::CREATE, P::VIEW]));
        foreach (['approve', 'activate', 'resubmit'] as $transition) {
            $this->postJson("/api/v1/customers/{$id}/{$transition}")->assertStatus(403);
        }
        $this->postJson("/api/v1/customers/{$id}/reassign", ['sales_representative_id' => null, 'reason' => 'x x x'])->assertStatus(403);
        $this->putJson("/api/v1/customers/{$id}/credit-terms", ['credit_limit' => '1', 'credit_period_days' => 1, 'reason' => 'abc'])->assertStatus(403);
    }

    #[Test]
    public function only_authorized_users_approve_and_the_workflow_is_enforced(): void
    {
        $id = $this->register($this->userWithPermissions([P::CREATE]));
        $approver = $this->userWithPermissions([P::APPROVE, P::CHANGE_STATUS, P::UPDATE]);
        $this->actingAs($approver);

        $this->postJson("/api/v1/customers/{$id}/activate")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->postJson("/api/v1/customers/{$id}/reject", ['reason' => 'BR copy missing'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson("/api/v1/customers/{$id}/resubmit")->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->postJson("/api/v1/customers/{$id}/approve")
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.approved_by.id', $approver->ulid);
        $this->postJson("/api/v1/customers/{$id}/approve")->assertStatus(422);
        $this->postJson("/api/v1/customers/{$id}/deactivate", ['reason' => 'Shop closed'])->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->postJson("/api/v1/customers/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        foreach (['rejected', 'resubmitted', 'approved', 'deactivated', 'activated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => "customer.{$event}", 'auditable_ulid' => $id]);
        }
    }

    #[Test]
    public function approved_customers_cannot_be_modified_without_the_dedicated_permission(): void
    {
        $editor = $this->userWithPermissions([P::CREATE, P::UPDATE]);
        $pendingId = $this->register($editor);
        $this->actingAs($editor)->putJson("/api/v1/customers/{$pendingId}", $this->payload(['shop_name' => 'Renamed']))
            ->assertOk()->assertJsonPath('data.shop_name', 'Renamed');

        $approvedId = $this->approved($editor, ['br_number' => 'PV 999']);
        $this->actingAs($editor)->putJson("/api/v1/customers/{$approvedId}", $this->payload(['br_number' => 'PV 999', 'shop_name' => 'Hijacked']))
            ->assertStatus(403);
        $this->assertDatabaseMissing('customers', ['shop_name' => 'Hijacked']);

        $senior = $this->userWithPermissions([P::UPDATE_APPROVED]);
        $this->actingAs($senior)->putJson("/api/v1/customers/{$approvedId}", $this->payload(['br_number' => 'PV 999', 'phone' => '0119999999']))
            ->assertOk()->assertJsonPath('data.phone', '0119999999');
        $this->assertDatabaseHas('audit_logs', ['event' => 'customer.updated', 'auditable_ulid' => $approvedId]);
    }

    #[Test]
    public function representative_and_credit_terms_cannot_be_changed_through_a_profile_update(): void
    {
        $editor = $this->userWithPermissions([P::CREATE, P::UPDATE]);
        $id = $this->register($editor);

        $this->actingAs($editor)->putJson("/api/v1/customers/{$id}", $this->payload([
            'credit_limit' => '999999',
            'sales_representative_id' => $this->salesRepresentative()->ulid,
        ]))->assertStatus(422)->assertJsonValidationErrors(['credit_limit', 'sales_representative_id']);
    }

    #[Test]
    public function reassignment_needs_permission_and_a_reason_and_is_recorded(): void
    {
        $first = $this->salesRepresentative();
        $second = $this->salesRepresentative();
        $id = $this->register($this->userWithPermissions([P::CREATE]), ['sales_representative_id' => $first->ulid]);

        $manager = $this->userWithPermissions([P::REASSIGN, P::VIEW]);
        $this->actingAs($manager);

        $this->postJson("/api/v1/customers/{$id}/reassign", ['sales_representative_id' => $second->ulid])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/customers/{$id}/reassign", ['sales_representative_id' => $first->ulid, 'reason' => 'No change'])
            ->assertStatus(422)->assertJsonPath('code', 'ASSIGNMENT_UNCHANGED');

        $this->postJson("/api/v1/customers/{$id}/reassign", ['sales_representative_id' => $second->ulid, 'reason' => 'Territory change'])
            ->assertOk()->assertJsonPath('data.sales_representative.id', $second->ulid);
        $this->postJson("/api/v1/customers/{$id}/reassign", ['sales_representative_id' => null, 'reason' => 'Handled by head office'])
            ->assertOk()->assertJsonPath('data.sales_representative', null);

        $this->getJson("/api/v1/customers/{$id}/assignments")
            ->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.from.id', $second->ulid)
            ->assertJsonPath('data.0.to', null)
            ->assertJsonPath('data.0.reason', 'Handled by head office')
            ->assertJsonPath('data.0.assigned_by.id', $manager->ulid)
            ->assertJsonPath('data.1.from.id', $first->ulid)
            ->assertJsonPath('data.1.to.id', $second->ulid);

        $this->assertDatabaseHas('audit_logs', ['event' => 'customer.reassigned', 'auditable_ulid' => $id]);
        $this->getJson("/api/v1/customers/{$id}/history")->assertOk()
            ->assertJsonPath('data.0.event', 'customer.reassigned')
            ->assertJsonPath('data.0.metadata.reason', 'Handled by head office')
            ->assertJsonPath('data.0.new_values.sales_representative', null)
            ->assertJsonPath('data.0.old_values.sales_representative', $second->code);
    }

    #[Test]
    public function credit_terms_change_needs_permission_and_reason_and_is_audited(): void
    {
        $id = $this->approved($this->userWithPermissions([P::CREATE]));
        $this->actingAs($this->userWithPermissions([P::MANAGE_CREDIT]));

        $this->putJson("/api/v1/customers/{$id}/credit-terms", ['credit_limit' => '100000', 'credit_period_days' => 30])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->putJson("/api/v1/customers/{$id}/credit-terms", ['credit_limit' => '100000.0001', 'credit_period_days' => 60, 'reason' => 'Good payment record'])
            ->assertOk()
            ->assertJsonPath('data.credit_limit.amount', '100000.0001')
            ->assertJsonPath('data.credit_period_days', 60);
        $this->putJson("/api/v1/customers/{$id}/credit-terms", ['credit_limit' => '100000.0001', 'credit_period_days' => 60, 'reason' => 'Again'])
            ->assertStatus(422)->assertJsonPath('code', 'CREDIT_TERMS_UNCHANGED');

        $this->assertDatabaseHas('audit_logs', ['event' => 'customer.credit_terms_changed', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function documents_follow_file_access_rules(): void
    {
        Storage::fake('local');
        $registrar = $this->userWithPermissions([P::CREATE]);
        $br = $this->fileRecord($registrar, FileCategory::BusinessRegistration);
        Storage::disk('local')->put($br->path, '%PDF-1.4');

        // Wrong category for the slot.
        $this->actingAs($registrar)->postJson('/api/v1/customers', $this->payload(['owner_nic_document_id' => $br->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('owner_nic_document_id');

        $id = $this->register($registrar, ['br_document_id' => $br->ulid]);

        $viewer = $this->userWithPermissions([P::VIEW, FilePermissions::VIEW]);
        $this->actingAs($viewer)->getJson("/api/v1/customers/{$id}")->assertOk()->assertJsonPath('data.br_document.id', $br->ulid);
        $this->getJson("/api/v1/files/{$br->ulid}/download")->assertStatus(403);
    }

    #[Test]
    public function customers_can_be_searched_and_filtered(): void
    {
        $rep = $this->salesRepresentative();
        $actor = $this->userWithPermissions([P::CREATE, P::VIEW]);
        $assigned = $this->register($actor, ['sales_representative_id' => $rep->ulid]);
        $this->register($actor, ['shop_name' => 'Galle Motors', 'br_number' => 'PV 2', 'district' => 'Galle', 'phone' => '0912222222']);

        $this->getJson('/api/v1/customers?search=galle')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.shop_name', 'Galle Motors');
        $this->getJson('/api/v1/customers?search=0912222')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/customers?filter[sales_representative_id]={$rep->ulid}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assigned);
        $this->getJson('/api/v1/customers?filter[sales_representative_id]=none')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/customers?filter[status]=active')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/customers?filter[district]=Galle&per_page=1')->assertOk()->assertJsonPath('meta.pagination.per_page', 1);
    }

    #[Test]
    public function customers_of_another_organization_are_not_found(): void
    {
        $foreign = new Customer($this->payload());
        $org = Organization::factory()->create();
        $foreign->forceFill([
            'organization_id' => $org->id, 'code' => 'SHP-X', 'credit_limit' => Amounts::parse('0', 'LKR'),
            'credit_period_days' => 30, 'status' => ApprovalStatus::PendingApproval,
        ])->save();

        $this->actingAs($this->userWithRole(SystemRole::Admin))->getJson("/api/v1/customers/{$foreign->ulid}")->assertStatus(404);
        $this->getJson('/api/v1/customers')->assertOk()->assertJsonCount(0, 'data');
    }

    #[Test]
    public function a_failed_registration_rolls_back_the_assignment_and_audit(): void
    {
        DocumentSequence::query()->where('document_type', DocumentType::ShopReference)->update(['is_active' => false]);
        $rep = $this->salesRepresentative();

        $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/customers', $this->payload(['sales_representative_id' => $rep->ulid]))
            ->assertStatus(422)->assertJsonPath('code', 'SEQUENCE_NOT_CONFIGURED');

        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('customer_representative_assignments', 0);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'customer.registered']);
    }
}
