<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Files\Enums\FileCategory;
use App\Modules\Suppliers\Enums\SupplierStatus;
use App\Modules\Suppliers\SupplierPermissions as P;
use App\Modules\System\Enums\DocumentType;
use App\Modules\System\Models\DocumentSequence;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class SupplierRegistrationTest extends SupplierTestCase
{
    #[Test]
    public function a_supplier_is_registered_as_a_draft_with_a_generated_code_terms_and_history(): void
    {
        $actor = $this->supplierAdmin();

        $id = $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.code', 'SUP-00001')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.business_registration_number', 'PV 55021')
            ->assertJsonPath('data.email', 'sales@lankaauto.example')
            ->assertJsonPath('data.is_usable_for_purchasing', false)
            ->assertJsonPath('data.current_terms.payment_terms_type', 'credit')
            ->assertJsonPath('data.current_terms.credit_limit', ['amount' => '500000.0000', 'currency' => 'LKR'])
            ->json('data.id');

        $second = $this->register($actor, ['name' => 'Second Supplier', 'business_registration_number' => null]);
        $this->assertSame('SUP-00002', $this->model($second)->code);

        $this->assertDatabaseHas('supplier_status_history', ['action' => 'created', 'to_status' => 'draft']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.created', 'auditable_ulid' => $id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_terms.changed', 'auditable_ulid' => $id]);
        $this->assertSame($this->organization()->id, $this->model($id)->organization_id);
    }

    #[Test]
    public function only_name_type_and_country_are_required_to_save_a_draft(): void
    {
        $this->actingAs($this->supplierAdmin())->postJson('/api/v1/suppliers', [
            'name' => 'Bare Minimum Ltd', 'supplier_type' => 'other', 'country_code' => 'SG',
        ])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.current_terms', null);

        $this->actingAs($this->supplierAdmin())->postJson('/api/v1/suppliers', [])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'supplier_type', 'country_code']);
    }

    #[Test]
    public function the_series_is_created_on_first_use_for_an_organization_without_one(): void
    {
        DocumentSequence::query()->where('organization_id', $this->organization()->id)
            ->where('document_type', DocumentType::SupplierReference)->delete();

        $this->actingAs($this->supplierAdmin())->postJson('/api/v1/suppliers', $this->payload())
            ->assertCreated()->assertJsonPath('data.code', 'SUP-00001');
    }

    #[Test]
    public function the_foundation_seeder_defines_the_supplier_series_for_every_organization(): void
    {
        $this->assertTrue(DocumentSequence::query()
            ->where('organization_id', $this->organization()->id)
            ->where('document_type', DocumentType::SupplierReference)->exists());
    }

    #[Test]
    public function registration_numbers_are_unique_per_country_not_globally(): void
    {
        $actor = $this->supplierAdmin();
        $this->register($actor, ['business_registration_number' => 'pv 55021']);

        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['name' => 'Duplicate', 'business_registration_number' => 'PV 55021']))
            ->assertStatus(422)->assertJsonValidationErrors(['business_registration_number']);

        // A foreign supplier may legitimately carry the same number string.
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->foreignPayload() + [])
            ->assertCreated();
        $this->actingAs($actor)->postJson('/api/v1/suppliers', array_merge($this->foreignPayload(), ['name' => 'Other', 'business_registration_number' => 'PV 55021', 'country_code' => 'IN']))
            ->assertCreated();
    }

    #[Test]
    public function registration_numbers_are_unique_only_within_the_organization(): void
    {
        $other = $this->otherOrganization();
        $this->foreignSupplier($other)->forceFill(['business_registration_number' => 'PV 55021', 'country_code' => 'LK'])->save();

        $this->actingAs($this->supplierAdmin())->postJson('/api/v1/suppliers', $this->payload())->assertCreated();
    }

    #[Test]
    public function a_registration_number_is_not_required_and_does_not_need_a_local_format(): void
    {
        $actor = $this->supplierAdmin();
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['business_registration_number' => null, 'name' => 'A']))->assertCreated();
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['business_registration_number' => null, 'name' => 'B']))->assertCreated();
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->foreignPayload())->assertCreated()
            ->assertJsonPath('data.business_registration_number', '91440300MA5XXXXXX1');
    }

    #[Test]
    public function local_and_foreign_types_must_match_the_country(): void
    {
        $actor = $this->supplierAdmin();

        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['supplier_type' => 'local', 'country_code' => 'CN']))
            ->assertStatus(422)->assertJsonValidationErrors(['country_code']);
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['supplier_type' => 'foreign', 'country_code' => 'LK']))
            ->assertStatus(422)->assertJsonValidationErrors(['country_code']);
        // Manufacturers, distributors, agents and "other" can be anywhere.
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['supplier_type' => 'manufacturer', 'country_code' => 'JP', 'business_registration_number' => null]))->assertCreated();
        $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload(['supplier_type' => 'distributor', 'country_code' => 'LK', 'business_registration_number' => null]))->assertCreated();
    }

    #[Test]
    public function contact_and_address_fields_are_validated(): void
    {
        $this->actingAs($this->supplierAdmin())->postJson('/api/v1/suppliers', $this->payload([
            'email' => 'not-an-email',
            'phone' => 'call me',
            'secondary_phone' => '12',
            'website' => 'ftp://nope',
            'country_code' => 'lanka',
            'supplier_type' => 'wholesaler',
        ]))->assertStatus(422)->assertJsonValidationErrors(['email', 'phone', 'secondary_phone', 'website', 'country_code', 'supplier_type']);
    }

    #[Test]
    public function registration_can_carry_a_bank_account_and_documents_only_with_their_permissions(): void
    {
        $writer = $this->userWithPermissions([P::VIEW, P::CREATE]);
        $this->actingAs($writer)->postJson('/api/v1/suppliers', $this->payload(['bank_account' => $this->bank()]))
            ->assertStatus(403);

        $full = $this->supplierAdmin();
        $file = $this->fileRecord($full, FileCategory::SupplierDocument);
        $id = $this->actingAs($full)->postJson('/api/v1/suppliers', $this->payload([
            'bank_account' => $this->bank(),
            'documents' => [['file_id' => $file->ulid, 'document_type' => 'business_registration', 'title' => 'BR']],
        ]))->assertCreated()->json('data.id');

        $this->assertDatabaseHas('supplier_bank_accounts', ['account_number_last4' => '7890', 'is_default' => 1]);
        $this->assertDatabaseHas('supplier_documents', ['document_type' => 'business_registration', 'title' => 'BR']);
        $this->assertNotEmpty($id);
    }

    #[Test]
    public function registering_twice_with_the_same_idempotency_key_creates_one_supplier(): void
    {
        $actor = $this->supplierAdmin();
        $key = 'supplier-create-'.str_repeat('a', 20);
        $payload = $this->payload();

        $first = $this->actingAs($actor)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/suppliers', $payload)->assertCreated();
        $second = $this->actingAs($actor)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/suppliers', $payload)->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('suppliers')->where('organization_id', $this->organization()->id)->count());
    }

    #[Test]
    public function unauthenticated_and_unauthorised_callers_are_refused(): void
    {
        $this->postJson('/api/v1/suppliers', $this->payload())->assertUnauthorized();
        $this->getJson('/api/v1/suppliers')->assertUnauthorized();

        $viewer = $this->userWithPermissions([P::VIEW]);
        $this->actingAs($viewer)->postJson('/api/v1/suppliers', $this->payload())->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::CREATE]))->getJson('/api/v1/suppliers')->assertForbidden();
    }

    #[Test]
    public function suppliers_of_another_organization_are_not_found(): void
    {
        $foreign = $this->foreignSupplier($this->otherOrganization());
        $actor = $this->supplierAdmin();

        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$foreign->ulid}")->assertNotFound();
        $this->actingAs($actor)->putJson("/api/v1/suppliers/{$foreign->ulid}", $this->payload())->assertNotFound();
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$foreign->ulid}/approve")->assertNotFound();
        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$foreign->ulid}/contacts")->assertNotFound();
        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$foreign->ulid}/terms")->assertNotFound();
        $this->actingAs($actor)->getJson("/api/v1/suppliers/{$foreign->ulid}/account/balance")->assertNotFound();
        $this->actingAs($actor)->getJson('/api/v1/suppliers')->assertJsonCount(0, 'data');
    }

    #[Test]
    public function the_profile_can_be_edited_until_it_is_submitted_then_only_with_the_approved_permission(): void
    {
        $maker = $this->userWithPermissions([P::VIEW, P::CREATE, P::UPDATE, P::SUBMIT]);
        $id = $this->register($maker);

        $this->actingAs($maker)->putJson("/api/v1/suppliers/{$id}", $this->payload(['name' => 'Renamed Draft']))
            ->assertOk()->assertJsonPath('data.name', 'Renamed Draft');

        $this->submitted($maker, $id);
        $this->actingAs($maker)->putJson("/api/v1/suppliers/{$id}", $this->payload(['name' => 'Under Review']))
            ->assertStatus(422)->assertJsonPath('code', 'SUPPLIER_LOCKED_FOR_REVIEW');

        $admin = $this->supplierAdmin();
        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/approve")->assertOk();
        $this->actingAs($maker)->putJson("/api/v1/suppliers/{$id}", $this->payload(['name' => 'Sneaky']))->assertForbidden();
        $this->actingAs($admin)->putJson("/api/v1/suppliers/{$id}", $this->payload(['name' => 'Approved Rename']))
            ->assertOk()->assertJsonPath('data.name', 'Approved Rename');

        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier.updated', 'auditable_ulid' => $id]);
        $this->assertSame(SupplierStatus::Approved, $this->model($id)->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function bank(): array
    {
        return ['account_name' => 'Lanka Auto Imports', 'bank_name' => 'Commercial Bank', 'account_number' => '1234567890', 'currency_code' => 'LKR'];
    }
}
