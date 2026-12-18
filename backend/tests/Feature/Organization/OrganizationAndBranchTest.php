<?php

namespace Tests\Feature\Organization;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OrganizationAndBranchTest extends TestCase
{
    #[Test]
    public function the_company_profile_can_be_viewed_and_updated_but_currency_is_locked(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $this->getJson('/api/v1/organization')
            ->assertOk()
            ->assertJsonPath('data.base_currency', 'LKR')
            ->assertJsonPath('data.timezone', 'Asia/Colombo');

        $this->putJson('/api/v1/organization', [
            'name' => 'Auto Diag Solution',
            'tax_identification_number' => '114567890-7000',
            'base_currency' => 'USD',
        ])->assertOk()
            ->assertJsonPath('data.tax_identification_number', '114567890-7000')
            ->assertJsonPath('data.base_currency', 'LKR');

        $this->assertDatabaseHas('audit_logs', ['event' => 'organization.updated']);
    }

    #[Test]
    public function managers_can_view_but_not_change_the_company_profile(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Manager));

        $this->getJson('/api/v1/organization')->assertOk();
        $this->putJson('/api/v1/organization', ['name' => 'X'])->assertStatus(403);
    }

    #[Test]
    public function branches_can_be_created_listed_and_updated(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $id = $this->postJson('/api/v1/branches', [
            'code' => 'kdy-01',
            'name' => 'Kandy Showroom',
            'type' => 'showroom',
            'city' => 'Kandy',
            'district' => 'Kandy',
        ])->assertCreated()
            ->assertJsonPath('data.code', 'KDY-01')
            ->json('data.id');

        $this->getJson('/api/v1/branches?filter[type]=showroom')->assertOk()->assertJsonPath('data.0.id', $id);

        $this->putJson("/api/v1/branches/{$id}", [
            'code' => 'KDY-01',
            'name' => 'Kandy Showroom',
            'type' => 'showroom',
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('audit_logs', ['event' => 'branch.created', 'auditable_ulid' => $id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'branch.deactivated', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function branch_codes_are_unique_per_organization(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $this->postJson('/api/v1/branches', ['code' => 'HO', 'name' => 'Dup', 'type' => 'outlet'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
    }

    #[Test]
    public function there_is_only_one_head_office_and_it_stays_active(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));
        $headOffice = Branch::query()->where('code', 'HO')->firstOrFail();

        $this->postJson('/api/v1/branches', ['code' => 'HO2', 'name' => 'Second HO', 'type' => 'head_office'])
            ->assertStatus(422)->assertJsonPath('code', 'HEAD_OFFICE_EXISTS');

        $this->putJson("/api/v1/branches/{$headOffice->ulid}", [
            'code' => 'HO', 'name' => 'Head Office', 'type' => 'head_office', 'is_active' => false,
        ])->assertStatus(422)->assertJsonPath('code', 'HEAD_OFFICE_REQUIRED');
    }

    #[Test]
    public function branches_of_another_organization_are_not_accessible(): void
    {
        $foreign = Branch::factory()->for(Organization::factory())->create();

        $this->actingAs($this->userWithRole(SystemRole::SuperAdmin))
            ->getJson("/api/v1/branches/{$foreign->ulid}")
            ->assertStatus(403);
    }

    #[Test]
    public function malformed_public_ids_return_404(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin))
            ->getJson('/api/v1/branches/1')
            ->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');
    }

    #[Test]
    public function business_settings_have_typed_defaults_and_are_validated(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Admin));

        $this->getJson('/api/v1/organization/settings')
            ->assertOk()
            ->assertJsonFragment(['key' => 'finance.default_credit_days', 'value' => 30]);

        $this->putJson('/api/v1/organization/settings', ['settings' => ['finance.default_credit_days' => 45]])
            ->assertOk()
            ->assertJsonFragment(['key' => 'finance.default_credit_days', 'value' => 45]);

        $this->putJson('/api/v1/organization/settings', ['settings' => ['finance.default_credit_days' => 999]])
            ->assertStatus(422);
        $this->putJson('/api/v1/organization/settings', ['settings' => ['unknown.key' => 1]])
            ->assertStatus(422);

        $this->assertDatabaseHas('audit_logs', ['event' => 'organization.settings_updated']);
    }
}
