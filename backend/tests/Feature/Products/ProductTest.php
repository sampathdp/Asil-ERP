<?php

namespace Tests\Feature\Products;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Products\ProductPermissions as P;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductTest extends TestCase
{
    private function unit(string $code = 'PCS'): UnitOfMeasure
    {
        return UnitOfMeasure::query()->where('organization_id', $this->organization()->id)->where('code', $code)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'part_number' => '04465-0K240',
            'description' => 'Brake pad set, front',
            'details' => 'Toyota Hilux 2015+',
            'unit_of_measure_id' => $this->unit('SET')->ulid,
            'barcode' => '4987654321098',
        ], $overrides);
    }

    #[Test]
    public function units_of_measure_are_seeded(): void
    {
        $this->actingAs($this->userWithPermissions([P::VIEW]))
            ->getJson('/api/v1/units-of-measure')
            ->assertOk()
            ->assertJsonFragment(['code' => 'PCS', 'allows_decimal' => false])
            ->assertJsonFragment(['code' => 'L', 'allows_decimal' => true]);
    }

    #[Test]
    public function a_product_is_created_with_category_and_unit(): void
    {
        $this->actingAs($this->userWithPermissions([P::VIEW, P::CREATE, P::MANAGE_CATALOG]));
        $brakes = $this->postJson('/api/v1/product-categories', ['code' => 'brk', 'name' => 'Brakes'])
            ->assertCreated()->assertJsonPath('data.code', 'BRK')->json('data.id');

        $id = $this->postJson('/api/v1/products', $this->payload(['category_id' => $brakes]))
            ->assertCreated()
            ->assertJsonPath('data.part_number', '04465-0K240')
            ->assertJsonPath('data.category.id', $brakes)
            ->assertJsonPath('data.unit.code', 'SET')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->assertDatabaseHas('products', ['ulid' => $id, 'part_number_normalized' => '044650K240']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'product.created', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function product_input_is_validated(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/products', ['part_number' => '***', 'barcode' => 'has space'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['part_number', 'description', 'unit_of_measure_id', 'barcode']);

        $foreignUnit = new UnitOfMeasure(['code' => 'PCS', 'name' => 'Piece']);
        $foreignUnit->organization_id = Organization::factory()->create()->id;
        $foreignUnit->save();
        $this->postJson('/api/v1/products', $this->payload(['unit_of_measure_id' => $foreignUnit->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('unit_of_measure_id');
    }

    #[Test]
    public function part_numbers_are_unique_ignoring_spacing_and_punctuation(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE, P::UPDATE]));
        $this->postJson('/api/v1/products', $this->payload())->assertCreated();

        foreach (['04465-0K240', '04465 0k240', '044650K240', '04465.0K.240'] as $duplicate) {
            $this->postJson('/api/v1/products', $this->payload(['part_number' => $duplicate, 'barcode' => null]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('part_number');
        }

        $this->postJson('/api/v1/products', $this->payload(['part_number' => '04465-0K241', 'barcode' => '4987654321098']))
            ->assertStatus(422)->assertJsonValidationErrors('barcode');

        // Editing a product keeps its own part number.
        $other = $this->postJson('/api/v1/products', $this->payload(['part_number' => '04465-0K241', 'barcode' => null]))->json('data.id');
        $this->putJson("/api/v1/products/{$other}", $this->payload(['part_number' => '04465-0K241', 'barcode' => null, 'description' => 'Rear']))
            ->assertOk();
        $this->putJson("/api/v1/products/{$other}", $this->payload(['part_number' => '044650K240', 'barcode' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('part_number');
    }

    #[Test]
    public function permissions_are_enforced(): void
    {
        $this->getJson('/api/v1/products')->assertStatus(401);

        $this->actingAs($this->userWithRole(SystemRole::Cashier));
        $this->getJson('/api/v1/products')->assertOk();
        $this->postJson('/api/v1/products', $this->payload())->assertStatus(403);
        $this->postJson('/api/v1/product-categories', ['code' => 'XX', 'name' => 'X'])->assertStatus(403);
        $this->postJson('/api/v1/units-of-measure', ['code' => 'XX', 'name' => 'X'])->assertStatus(403);

        $id = $this->actingAs($this->userWithPermissions([P::CREATE]))->postJson('/api/v1/products', $this->payload())->json('data.id');
        $this->postJson("/api/v1/products/{$id}/deactivate")->assertStatus(403);
    }

    #[Test]
    public function products_can_be_activated_and_deactivated(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE, P::CHANGE_STATUS, P::VIEW]));
        $id = $this->postJson('/api/v1/products', $this->payload())->json('data.id');

        $this->postJson("/api/v1/products/{$id}/activate")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->postJson("/api/v1/products/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("/api/v1/products/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);

        $this->getJson("/api/v1/products/{$id}/history")->assertOk()
            ->assertJsonPath('data.0.event', 'product.activated')
            ->assertJsonPath('data.1.event', 'product.deactivated');
    }

    #[Test]
    public function products_can_be_searched_by_normalized_part_number_and_filtered(): void
    {
        $this->actingAs($this->userWithPermissions([P::CREATE, P::VIEW, P::MANAGE_CATALOG, P::CHANGE_STATUS]));
        $filters = $this->postJson('/api/v1/product-categories', ['code' => 'FLT', 'name' => 'Filters'])->json('data.id');
        $this->postJson('/api/v1/products', $this->payload())->assertCreated();
        $oil = $this->postJson('/api/v1/products', $this->payload([
            'part_number' => '90915-YZZE1', 'description' => 'Oil filter', 'barcode' => null, 'category_id' => $filters,
            'unit_of_measure_id' => $this->unit()->ulid,
        ]))->json('data.id');
        $this->postJson("/api/v1/products/{$oil}/deactivate")->assertOk();

        $this->getJson('/api/v1/products?search=90915yz')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $oil);
        $this->getJson('/api/v1/products?search='.urlencode('04465 0K'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?search=brake')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?search=4987654321098')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?search=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/products?filter[category_id]={$filters}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?filter[is_active]=1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/products?sort=-part_number')->assertOk()->assertJsonPath('data.0.id', $oil);
    }

    #[Test]
    public function categories_form_a_tree_without_cycles_and_inactive_ones_cannot_be_chosen(): void
    {
        $this->actingAs($this->userWithPermissions([P::VIEW, P::CREATE, P::MANAGE_CATALOG]));
        $engine = $this->postJson('/api/v1/product-categories', ['code' => 'ENG', 'name' => 'Engine'])->json('data.id');
        $filters = $this->postJson('/api/v1/product-categories', ['code' => 'ENG-FLT', 'name' => 'Engine filters', 'parent_id' => $engine])
            ->assertCreated()->assertJsonPath('data.parent.id', $engine)->json('data.id');

        $this->putJson("/api/v1/product-categories/{$engine}", ['code' => 'ENG', 'name' => 'Engine', 'parent_id' => $filters])
            ->assertStatus(422)->assertJsonPath('code', 'CATEGORY_CYCLE');
        $this->putJson("/api/v1/product-categories/{$engine}", ['code' => 'ENG', 'name' => 'Engine', 'parent_id' => $engine])
            ->assertStatus(422)->assertJsonPath('code', 'CATEGORY_CYCLE');
        $this->postJson('/api/v1/product-categories', ['code' => 'ENG', 'name' => 'Duplicate'])
            ->assertStatus(422)->assertJsonValidationErrors('code');

        $this->getJson('/api/v1/product-categories?filter[parent_id]=none')->assertOk()->assertJsonCount(1, 'data');

        $this->putJson("/api/v1/product-categories/{$filters}", ['code' => 'ENG-FLT', 'name' => 'Engine filters', 'parent_id' => $engine, 'is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/products', $this->payload(['category_id' => $filters]))
            ->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    #[Test]
    public function units_can_be_added_and_codes_are_unique(): void
    {
        $this->actingAs($this->userWithPermissions([P::VIEW, P::MANAGE_CATALOG]));

        $id = $this->postJson('/api/v1/units-of-measure', ['code' => 'can', 'name' => 'Can', 'allows_decimal' => false])
            ->assertCreated()->assertJsonPath('data.code', 'CAN')->json('data.id');
        $this->postJson('/api/v1/units-of-measure', ['code' => 'PCS', 'name' => 'Pieces again'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson("/api/v1/units-of-measure/{$id}", ['code' => 'CAN', 'name' => 'Tin can', 'is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('audit_logs', ['event' => 'unit_of_measure.updated', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function products_of_another_organization_are_not_found(): void
    {
        $org = Organization::factory()->create();
        $unit = new UnitOfMeasure(['code' => 'PCS', 'name' => 'Piece']);
        $unit->organization_id = $org->id;
        $unit->save();
        $foreign = new Product(['part_number' => 'X1', 'description' => 'Foreign']);
        $foreign->forceFill(['organization_id' => $org->id, 'part_number_normalized' => 'X1', 'unit_of_measure_id' => $unit->id, 'is_active' => true])->save();

        $this->actingAs($this->userWithRole(SystemRole::Admin))->getJson("/api/v1/products/{$foreign->ulid}")->assertStatus(404);
        $this->putJson("/api/v1/units-of-measure/{$unit->ulid}", ['code' => 'PCS', 'name' => 'Hacked'])->assertStatus(404);
    }
}
