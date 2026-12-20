<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Suppliers\Enums\SupplierAccountStatus;
use App\Modules\Suppliers\Services\SupplierDirectory;
use App\Modules\Suppliers\SupplierPermissions as P;
use PHPUnit\Framework\Attributes\Test;

class SupplierLifecycleTest extends SupplierTestCase
{
    #[Test]
    public function a_supplier_walks_draft_to_active_and_every_step_is_recorded(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.is_usable_for_purchasing', false)
            ->assertJsonPath('data.approved_by.id', $actor->ulid);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.is_usable_for_purchasing', true);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Contract ended'])->assertOk()
            ->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.status_reason', 'Contract ended');
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');

        $history = $this->actingAs($actor)->getJson("/api/v1/suppliers/{$id}/approval-history")->assertOk();
        $this->assertSame(
            ['activated', 'deactivated', 'activated', 'approved', 'submitted', 'created'],
            array_column($history->json('data'), 'action'),
        );
        $history->assertJsonPath('data.0.performed_by.id', $actor->ulid);

        foreach (['supplier.submitted', 'supplier.approved', 'supplier.activated', 'supplier.deactivated'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => $event, 'auditable_ulid' => $id]);
        }
    }

    #[Test]
    public function rejection_needs_a_reason_and_a_rejected_supplier_can_be_corrected_and_resubmitted(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->submitted($actor, $this->register($actor));

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/reject", [])->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/reject", ['reason' => 'ab'])->assertStatus(422);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/reject", ['reason' => 'Missing registration documents'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.status_reason', 'Missing registration documents');

        // Rejected suppliers are editable again, then resubmitted.
        $this->actingAs($actor)->putJson("/api/v1/suppliers/{$id}", $this->payload(['name' => 'Corrected Name']))->assertOk();
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/resubmit")->assertOk()->assertJsonPath('data.status', 'pending_approval');

        $this->assertDatabaseHas('supplier_status_history', ['action' => 'rejected', 'reason' => 'Missing registration documents']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.rejected', 'auditable_ulid' => $id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.resubmitted', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function invalid_transitions_are_refused(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);

        foreach (['approve', 'activate', 'resubmit'] as $action) {
            $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/{$action}")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        }
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/reject", ['reason' => 'Not submitted'])->assertStatus(422);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Never active'])->assertStatus(422);

        $this->approved($actor, $id);
        // Approved is not active: it cannot be deactivated, nor approved again or resubmitted.
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Not yet active'])->assertStatus(422);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/approve")->assertStatus(422);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/submit")->assertStatus(422);
    }

    #[Test]
    public function submission_needs_an_address_a_way_to_reach_the_supplier_and_terms(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->actingAs($actor)->postJson('/api/v1/suppliers', [
            'name' => 'Sparse Ltd', 'supplier_type' => 'foreign', 'country_code' => 'JP',
        ])->assertCreated()->json('data.id');

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/submit")
            ->assertStatus(422)->assertJsonPath('code', 'SUPPLIER_INCOMPLETE')
            ->assertJsonStructure(['errors' => ['address_line1', 'email', 'terms']]);

        $this->actingAs($actor)->putJson("/api/v1/suppliers/{$id}", ['name' => 'Sparse Ltd', 'supplier_type' => 'foreign', 'country_code' => 'JP', 'address_line1' => 'Tokyo 1-1', 'phone' => '+81 3 1234 5678'])->assertOk();
        $this->actingAs($actor)->putJson("/api/v1/suppliers/{$id}/terms", $this->terms(['currency_code' => 'JPY']))->assertCreated();
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/submit")->assertOk();
    }

    #[Test]
    public function each_action_needs_its_own_permission(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);

        $this->actingAs($this->userWithPermissions([P::VIEW]))->postJson("/api/v1/suppliers/{$id}/submit")->assertForbidden();
        $this->submitted($admin, $id);
        $this->actingAs($this->userWithPermissions([P::VIEW, P::SUBMIT]))->postJson("/api/v1/suppliers/{$id}/approve")->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW, P::APPROVE]))->postJson("/api/v1/suppliers/{$id}/reject", ['reason' => 'Because'])->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::VIEW, P::REJECT]))->postJson("/api/v1/suppliers/{$id}/approve")->assertForbidden();
        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/approve")->assertOk();
        $this->actingAs($this->userWithPermissions([P::VIEW, P::APPROVE]))->postJson("/api/v1/suppliers/{$id}/activate")->assertForbidden();
    }

    #[Test]
    public function approval_creates_the_account_in_the_terms_currency_and_activation_opens_it(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor, ['terms' => $this->terms(['currency_code' => 'USD'])]);

        $this->assertDatabaseMissing('supplier_accounts', ['account_reference' => 'SUP-00001']);
        $this->approved($actor, $id);

        $supplier = $this->model($id);
        $account = $supplier->account;
        $this->assertSame('SUP-00001', $account->account_reference);
        $this->assertSame('USD', $account->currency_code);
        $this->assertSame(SupplierAccountStatus::Pending, $account->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_account.created', 'auditable_ulid' => $id]);

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk();
        $this->assertSame(SupplierAccountStatus::Open, $account->fresh()->status);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Paused'])->assertOk();
        $this->assertSame(SupplierAccountStatus::Suspended, $account->fresh()->status);
    }

    #[Test]
    public function only_active_suppliers_can_be_used_for_new_purchasing_documents(): void
    {
        $actor = $this->supplierAdmin();
        $directory = app(SupplierDirectory::class);
        $id = $this->register($actor);

        foreach ([fn () => null, fn () => $this->submitted($actor, $id), fn () => $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/approve")] as $step) {
            $step();
            try {
                $directory->usable($this->model($id));
                $this->fail('A supplier that is not active must not be usable.');
            } catch (BusinessRuleViolation $e) {
                $this->assertSame('SUPPLIER_NOT_USABLE', $e->errorCode);
            }
        }

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk();
        $this->assertSame($id, $directory->usable($this->model($id))->ulid);
        $this->assertSame($id, $directory->findUsable($this->organization()->id, $id)->ulid);

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Ended'])->assertOk();
        $this->expectException(BusinessRuleViolation::class);
        $directory->usable($this->model($id));
    }

    #[Test]
    public function deactivation_keeps_every_record_and_there_is_no_delete_endpoint(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->active($actor);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/contacts", ['name' => 'Kasun'])->assertCreated();

        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/deactivate", ['reason' => 'Ended'])->assertOk();

        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$id}")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$id}/contacts")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$id}/terms")->assertOk();
        $this->actingAs($actor)->deleteJson("/api/v1/suppliers/{$id}")->assertStatus(405);
        $this->assertDatabaseHas('suppliers', ['ulid' => $id, 'status' => 'inactive']);
    }

    #[Test]
    public function the_change_history_shows_events_only_the_caller_may_see(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->active($admin);
        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/contacts", ['name' => 'Kasun'])->assertCreated();

        $events = fn ($user) => array_column($this->actingAs($user)->getJson("/api/v1/suppliers/{$id}/history?per_page=100")->assertOk()->json('data'), 'event');

        $all = $events($admin);
        $this->assertContains('supplier_terms.changed', $all);
        $this->assertContains('supplier_contact.created', $all);
        $this->assertContains('supplier.approved', $all);

        $limited = $events($this->userWithPermissions([P::VIEW]));
        $this->assertContains('supplier.approved', $limited);
        $this->assertNotContains('supplier_terms.changed', $limited);
        $this->assertNotContains('supplier_contact.created', $limited);
        $this->assertNotContains('supplier_account.created', $limited);
    }
}
