<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Suppliers\SupplierPermissions as P;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;

class SupplierContactsTest extends SupplierTestCase
{
    private function add(string $supplierId, string $name, array $extra = []): string
    {
        return $this->postJson("/api/v1/suppliers/{$supplierId}/contacts", ['name' => $name, ...$extra])->assertCreated()->json('data.id');
    }

    #[Test]
    public function a_supplier_has_many_contacts_and_the_first_active_one_is_primary(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);
        $this->actingAs($actor);

        $first = $this->add($id, 'Nimal', [
            'designation' => 'Sales manager', 'department' => 'Sales', 'email' => 'Nimal@Example.com',
            'mobile' => '0771234567', 'office_phone' => '0112345678', 'whatsapp_number' => '0771234568', 'notes' => 'Speaks Sinhala',
        ]);
        $second = $this->add($id, 'Kamala');

        $list = $this->getJson("/api/v1/suppliers/{$id}/contacts")->assertOk()->assertJsonCount(2, 'data');
        $list->assertJsonPath('data.0.id', $first)->assertJsonPath('data.0.is_primary', true)
            ->assertJsonPath('data.0.email', 'nimal@example.com')->assertJsonPath('data.1.is_primary', false);
        $this->assertNotSame($first, $second);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_contact.created', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function changing_the_primary_contact_demotes_the_previous_one_in_the_same_step(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);
        $this->actingAs($actor);
        $first = $this->add($id, 'Nimal');
        $second = $this->add($id, 'Kamala');

        $this->postJson("/api/v1/suppliers/{$id}/contacts/{$second}/primary")->assertOk()->assertJsonPath('data.is_primary', true);

        $contacts = $this->getJson("/api/v1/suppliers/{$id}/contacts")->json('data');
        $this->assertSame([$second], array_column(array_filter($contacts, fn ($c) => $c['is_primary']), 'id'));
        $this->assertSame(1, DB::table('supplier_contacts')->where('supplier_id', $this->model($id)->id)->where('is_primary', 1)->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_contact.primary_changed', 'auditable_ulid' => $id]);

        // Creating a contact as primary also demotes.
        $third = $this->add($id, 'Sunil', ['is_primary' => true]);
        $primaries = array_column(array_filter($this->getJson("/api/v1/suppliers/{$id}/contacts")->json('data'), fn ($c) => $c['is_primary']), 'id');
        $this->assertSame([$third], $primaries);
        $this->assertNotSame($first, $third);
    }

    #[Test]
    public function the_database_refuses_a_second_active_primary_contact(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);
        $this->actingAs($actor);
        $this->add($id, 'Nimal');
        $supplierId = $this->model($id)->id;

        $this->expectException(QueryException::class);
        DB::table('supplier_contacts')->insert([
            'ulid' => (string) Str::ulid(), 'supplier_id' => $supplierId, 'name' => 'Rogue',
            'is_primary' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    #[Test]
    public function inactive_contacts_are_kept_cannot_be_primary_and_lose_the_flag(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);
        $this->actingAs($actor);
        $first = $this->add($id, 'Nimal');
        $second = $this->add($id, 'Kamala');

        $this->postJson("/api/v1/suppliers/{$id}/contacts/{$first}/deactivate")->assertOk()
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.is_primary', false);
        $this->postJson("/api/v1/suppliers/{$id}/contacts/{$first}/primary")->assertStatus(422)->assertJsonPath('code', 'CONTACT_INACTIVE');
        $this->getJson("/api/v1/suppliers/{$id}/contacts")->assertJsonCount(2, 'data');

        $this->postJson("/api/v1/suppliers/{$id}/contacts/{$first}/activate")->assertOk()->assertJsonPath('data.is_active', true);
        $this->postJson("/api/v1/suppliers/{$id}/contacts/{$second}/primary")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_contact.deactivated', 'auditable_ulid' => $id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_contact.activated', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function contacts_can_be_edited_and_the_change_is_audited(): void
    {
        $actor = $this->supplierAdmin();
        $id = $this->register($actor);
        $this->actingAs($actor);
        $contact = $this->add($id, 'Nimal');

        $this->putJson("/api/v1/suppliers/{$id}/contacts/{$contact}", ['name' => 'Nimal P.', 'designation' => 'Director', 'mobile' => '0770000000'])
            ->assertOk()->assertJsonPath('data.name', 'Nimal P.')->assertJsonPath('data.designation', 'Director');
        $this->assertDatabaseHas('audit_logs', ['event' => 'supplier_contact.updated', 'auditable_ulid' => $id]);

        $this->putJson("/api/v1/suppliers/{$id}/contacts/{$contact}", ['name' => '', 'email' => 'bad', 'mobile' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'email', 'mobile']);
    }

    #[Test]
    public function a_contact_cannot_be_reached_through_another_supplier_or_organization(): void
    {
        $actor = $this->supplierAdmin();
        $one = $this->register($actor, ['business_registration_number' => null]);
        $two = $this->register($actor, ['business_registration_number' => null, 'name' => 'Other']);
        $this->actingAs($actor);
        $contact = $this->add($one, 'Nimal');

        $this->putJson("/api/v1/suppliers/{$two}/contacts/{$contact}", ['name' => 'Hijack'])->assertNotFound();
        $this->postJson("/api/v1/suppliers/{$two}/contacts/{$contact}/primary")->assertNotFound();
        $this->postJson("/api/v1/suppliers/{$two}/contacts/{$contact}/deactivate")->assertNotFound();

        $foreign = $this->foreignSupplier($this->otherOrganization());
        $this->getJson("/api/v1/suppliers/{$foreign->ulid}/contacts")->assertNotFound();
        $this->postJson("/api/v1/suppliers/{$foreign->ulid}/contacts", ['name' => 'X'])->assertNotFound();
    }

    #[Test]
    public function contacts_need_their_own_permissions(): void
    {
        $admin = $this->supplierAdmin();
        $id = $this->register($admin);
        $this->actingAs($admin);
        $contact = $this->add($id, 'Nimal');

        $viewer = $this->userWithPermissions([P::VIEW]);
        $this->actingAs($viewer)->getJson("/api/v1/suppliers/{$id}/contacts")->assertForbidden();
        $this->actingAs($viewer)->getJson("/api/v1/suppliers/{$id}")->assertOk()->assertJsonMissingPath('data.primary_contact');

        $reader = $this->userWithPermissions([P::VIEW, P::VIEW_CONTACTS]);
        $this->actingAs($reader)->getJson("/api/v1/suppliers/{$id}/contacts")->assertOk();
        $this->actingAs($reader)->getJson("/api/v1/suppliers/{$id}")->assertOk()->assertJsonPath('data.primary_contact.id', $contact);
        $this->actingAs($reader)->postJson("/api/v1/suppliers/{$id}/contacts", ['name' => 'X'])->assertForbidden();
        $this->actingAs($reader)->postJson("/api/v1/suppliers/{$id}/contacts/{$contact}/deactivate")->assertForbidden();
        // Managing contacts without being allowed to see suppliers at all is refused too.
        $this->actingAs($this->userWithPermissions([P::MANAGE_CONTACTS]))->postJson("/api/v1/suppliers/{$id}/contacts", ['name' => 'X'])->assertForbidden();
    }
}
