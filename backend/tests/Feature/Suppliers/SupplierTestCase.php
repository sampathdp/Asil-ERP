<?php

namespace Tests\Feature\Suppliers;

use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\Suppliers\Models\Supplier;
use App\Modules\Suppliers\SupplierPermissions as P;
use Tests\TestCase;

/**
 * Shared helpers: a payload that satisfies registration, and shortcuts to walk
 * a supplier through its lifecycle with the right permissions.
 */
abstract class SupplierTestCase extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Lanka Auto Imports',
            'supplier_type' => 'local',
            'business_registration_number' => 'pv 55021',
            'tax_registration_number' => 'TIN-998877',
            'contact_person' => 'Nimal Perera',
            'email' => 'Sales@LankaAuto.example',
            'phone' => '011 234 5678',
            'secondary_phone' => '+94 77 123 4567',
            'website' => 'https://lankaauto.example',
            'address_line1' => '12 Union Place',
            'city' => 'Colombo',
            'country_code' => 'LK',
            'terms' => $this->terms(),
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function terms(array $overrides = []): array
    {
        return array_merge([
            'payment_terms_type' => 'credit',
            'credit_period_days' => 30,
            'credit_limit' => '500000.00',
            'currency_code' => 'LKR',
            'default_payment_method' => 'bank_transfer',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    protected function foreignPayload(): array
    {
        return $this->payload([
            'name' => 'Shenzhen Parts Co',
            'supplier_type' => 'foreign',
            'business_registration_number' => '91440300MA5XXXXXX1',
            'tax_registration_number' => null,
            'email' => 'export@szparts.example',
            'phone' => '+86 755 1234 5678',
            'secondary_phone' => null,
            'website' => null,
            'address_line1' => 'Futian District',
            'city' => 'Shenzhen',
            'country_code' => 'CN',
            'terms' => $this->terms(['payment_terms_type' => 'advance_payment', 'credit_period_days' => null, 'credit_limit' => null, 'currency_code' => 'USD']),
        ]);
    }

    /**
     * All supplier permissions, for a user who runs the whole workflow.
     */
    protected function supplierAdmin(): User
    {
        return $this->userWithPermissions([
            P::VIEW, P::CREATE, P::UPDATE, P::UPDATE_APPROVED, P::SUBMIT, P::APPROVE, P::REJECT, P::CHANGE_STATUS,
            P::VIEW_CONTACTS, P::MANAGE_CONTACTS, P::VIEW_DOCUMENTS, P::MANAGE_DOCUMENTS, P::VIEW_TERMS, P::MANAGE_TERMS,
            P::VIEW_BANK_DETAILS, P::MANAGE_BANK_DETAILS, P::VIEW_ACCOUNTS, P::MANAGE_ACCOUNTS, P::VIEW_BALANCES,
            P::VIEW_TRANSACTIONS, P::VIEW_REPORTS,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function register(User $actor, array $overrides = []): string
    {
        return $this->actingAs($actor)->postJson('/api/v1/suppliers', $this->payload($overrides))
            ->assertCreated()->json('data.id');
    }

    protected function submitted(User $actor, string $id): string
    {
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/submit")->assertOk();

        return $id;
    }

    protected function approved(User $actor, string $id): string
    {
        $this->submitted($actor, $id);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/approve")->assertOk();

        return $id;
    }

    protected function active(User $actor, ?string $id = null): string
    {
        $id ??= $this->register($actor);
        $this->approved($actor, $id);
        $this->actingAs($actor)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk();

        return $id;
    }

    protected function model(string $ulid): Supplier
    {
        return Supplier::query()->where('ulid', $ulid)->firstOrFail();
    }

    protected function otherOrganization(): Organization
    {
        return Organization::factory()->create();
    }

    /**
     * A supplier row of another organisation (bypassing the API).
     */
    protected function foreignSupplier(Organization $organization): Supplier
    {
        $supplier = new Supplier(['name' => 'Elsewhere Ltd', 'supplier_type' => 'foreign', 'country_code' => 'IN']);
        $supplier->forceFill([
            'organization_id' => $organization->id,
            'code' => 'SUP-X'.random_int(1000, 9999),
            'status' => 'active',
        ])->save();

        return $supplier->fresh();
    }
}
