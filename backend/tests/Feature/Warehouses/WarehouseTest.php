<?php

namespace Tests\Feature\Warehouses;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Organization\Enums\BranchType;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\WarehousePermissions as P;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WarehouseTest extends TestCase
{
    private function headOffice(): Branch
    {
        return Branch::query()->where('organization_id', $this->organization()->id)->where('code', 'HO')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'wh-main',
            'name' => 'Main warehouse',
            'branch_id' => $this->headOffice()->ulid,
            'city' => 'Colombo',
        ], $overrides);
    }

    private function product(string $partNumber, string $unitCode = 'PCS', bool $active = true): Product
    {
        $unit = UnitOfMeasure::query()->where('organization_id', $this->organization()->id)->where('code', $unitCode)->firstOrFail();
        $product = new Product(['part_number' => $partNumber, 'description' => "Part {$partNumber}"]);
        $product->forceFill([
            'organization_id' => $this->organization()->id,
            'part_number_normalized' => Product::normalizePartNumber($partNumber),
            'unit_of_measure_id' => $unit->id,
            'is_active' => $active,
        ])->save();

        return $product;
    }

    private function warehouse(): string
    {
        return $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/warehouses', $this->payload())->assertCreated()->json('data.id');
    }

    #[Test]
    public function a_warehouse_is_registered_updated_and_deactivated(): void
    {
        $this->actingAs($this->userWithPermissions([P::VIEW, P::CREATE, P::UPDATE, P::CHANGE_STATUS]));

        $id = $this->postJson('/api/v1/warehouses', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.code', 'WH-MAIN')
            ->assertJsonPath('data.branch.code', 'HO')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->putJson("/api/v1/warehouses/{$id}", $this->payload(['name' => 'Central warehouse']))
            ->assertOk()->assertJsonPath('data.name', 'Central warehouse');
        $this->postJson("/api/v1/warehouses/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("/api/v1/warehouses/{$id}/deactivate")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->postJson("/api/v1/warehouses/{$id}/activate")->assertOk();

        $this->getJson("/api/v1/warehouses/{$id}/history")->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/v1/warehouses?search=central&filter[is_active]=1')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function warehouse_input_and_codes_are_validated(): void
    {
        $this->warehouse();
        $this->actingAs($this->userWithPermissions([P::CREATE]));

        $this->postJson('/api/v1/warehouses', $this->payload())->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/warehouses', ['code' => '!'])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'branch_id']);

        $closed = new Branch(['code' => 'OLD', 'name' => 'Closed', 'type' => BranchType::Outlet, 'is_active' => false]);
        $closed->organization()->associate($this->organization());
        $closed->save();
        $this->postJson('/api/v1/warehouses', $this->payload(['code' => 'WH-2', 'branch_id' => $closed->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('branch_id');

        $foreign = Branch::factory()->for(Organization::factory())->create();
        $this->postJson('/api/v1/warehouses', $this->payload(['code' => 'WH-3', 'branch_id' => $foreign->ulid]))
            ->assertStatus(422)->assertJsonValidationErrors('branch_id');
    }

    #[Test]
    public function warehouse_permissions_are_enforced(): void
    {
        $this->getJson('/api/v1/warehouses')->assertStatus(401);
        $id = $this->warehouse();

        $this->actingAs($this->userWithRole(SystemRole::Manager));
        $this->getJson('/api/v1/warehouses')->assertOk();
        $this->postJson('/api/v1/warehouses', $this->payload(['code' => 'X1']))->assertStatus(403);
        $this->putJson("/api/v1/warehouses/{$id}", $this->payload())->assertStatus(403);
        $this->postJson("/api/v1/warehouses/{$id}/deactivate")->assertStatus(403);
        $this->postJson("/api/v1/warehouses/{$id}/locations", ['code' => 'A', 'name' => 'A', 'type' => 'zone'])->assertStatus(403);
        $this->postJson('/api/v1/opening-stock-batches', ['warehouse_id' => $id, 'as_of_date' => '2026-12-31'])->assertStatus(403);
    }

    #[Test]
    public function locations_form_a_tree_inside_one_warehouse(): void
    {
        $id = $this->warehouse();
        $other = $this->actingAs($this->userWithPermissions([P::CREATE]))
            ->postJson('/api/v1/warehouses', $this->payload(['code' => 'WH-2']))->json('data.id');
        $this->actingAs($this->userWithPermissions([P::VIEW, P::MANAGE_LOCATIONS]));

        $zone = $this->postJson("/api/v1/warehouses/{$id}/locations", ['code' => 'a', 'name' => 'Zone A', 'type' => 'zone'])
            ->assertCreated()->assertJsonPath('data.code', 'A')->assertJsonPath('data.parent_id', null)->json('data.id');
        $rack = $this->postJson("/api/v1/warehouses/{$id}/locations", ['code' => 'A-01', 'name' => 'Rack 1', 'type' => 'rack', 'parent_id' => $zone])
            ->assertCreated()->assertJsonPath('data.parent_id', $zone)->json('data.id');

        $this->postJson("/api/v1/warehouses/{$id}/locations", ['code' => 'A', 'name' => 'Dup', 'type' => 'zone'])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        // Same code is fine in another warehouse; a parent from another warehouse is not.
        $this->postJson("/api/v1/warehouses/{$other}/locations", ['code' => 'A', 'name' => 'Zone A', 'type' => 'zone'])->assertCreated();
        $this->postJson("/api/v1/warehouses/{$other}/locations", ['code' => 'B', 'name' => 'B', 'type' => 'zone', 'parent_id' => $zone])
            ->assertStatus(422)->assertJsonValidationErrors('parent_id');

        $this->putJson("/api/v1/warehouses/{$id}/locations/{$zone}", ['code' => 'A', 'name' => 'Zone A', 'type' => 'zone', 'parent_id' => $rack])
            ->assertStatus(422)->assertJsonPath('code', 'LOCATION_CYCLE');
        // A location cannot be addressed through another warehouse.
        $this->putJson("/api/v1/warehouses/{$other}/locations/{$zone}", ['code' => 'A', 'name' => 'Zone A', 'type' => 'zone'])->assertStatus(404);

        $this->getJson("/api/v1/warehouses/{$id}/locations")->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function opening_stock_is_prepared_submitted_and_reopened(): void
    {
        $id = $this->warehouse();
        $pads = $this->product('BP-1');
        $oil = $this->product('OIL-1', 'L');
        $this->actingAs($this->userWithPermissions([P::VIEW, P::MANAGE_LOCATIONS]));
        $bin = $this->postJson("/api/v1/warehouses/{$id}/locations", ['code' => 'B-1', 'name' => 'Bin 1', 'type' => 'bin'])->json('data.id');

        $preparer = $this->userWithPermissions([P::VIEW, P::PREPARE_OPENING_STOCK]);
        $this->actingAs($preparer);
        $batch = $this->postJson('/api/v1/opening-stock-batches', ['warehouse_id' => $id, 'as_of_date' => '2026-12-31', 'notes' => 'Year-end count'])
            ->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.line_count', 0)->json('data.id');

        $this->postJson("/api/v1/opening-stock-batches/{$batch}/submit")->assertStatus(422)->assertJsonPath('code', 'OPENING_STOCK_EMPTY');

        $line = $this->postJson("/api/v1/opening-stock-batches/{$batch}/lines", [
            'product_id' => $pads->ulid, 'location_id' => $bin, 'quantity' => '12', 'unit_cost' => '850.50',
        ])->assertCreated()
            ->assertJsonPath('data.quantity', '12.0000')
            ->assertJsonPath('data.unit_cost', ['amount' => '850.5000', 'currency' => 'LKR'])
            ->assertJsonPath('data.location.code', 'B-1')
            ->json('data.id');
        $this->postJson("/api/v1/opening-stock-batches/{$batch}/lines", ['product_id' => $oil->ulid, 'quantity' => '20.5'])->assertCreated();

        $this->putJson("/api/v1/opening-stock-batches/{$batch}/lines/{$line}", ['product_id' => $pads->ulid, 'location_id' => $bin, 'quantity' => '14'])
            ->assertOk()->assertJsonPath('data.quantity', '14.0000')->assertJsonPath('data.unit_cost', null);

        $this->postJson("/api/v1/opening-stock-batches/{$batch}/submit")
            ->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.submitted_by.id', $preparer->ulid)
            ->assertJsonCount(2, 'data.lines');

        // Locked after submission.
        $this->postJson("/api/v1/opening-stock-batches/{$batch}/lines", ['product_id' => $oil->ulid, 'quantity' => '1', 'location_id' => $bin])
            ->assertStatus(422)->assertJsonPath('code', 'OPENING_STOCK_LOCKED');
        $this->deleteJson("/api/v1/opening-stock-batches/{$batch}/lines/{$line}")->assertStatus(422);
        $this->postJson("/api/v1/opening-stock-batches/{$batch}/reopen", ['reason' => 'Recount'])->assertStatus(403);

        $this->actingAs($this->userWithPermissions([P::VIEW, P::REVIEW_OPENING_STOCK]))
            ->postJson("/api/v1/opening-stock-batches/{$batch}/reopen", ['reason' => 'Recount bin 1'])
            ->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.submitted_at', null);

        $this->actingAs($preparer)->deleteJson("/api/v1/opening-stock-batches/{$batch}/lines/{$line}")->assertOk();
        $this->getJson("/api/v1/opening-stock-batches/{$batch}")->assertOk()->assertJsonCount(1, 'data.lines');

        $events = collect($this->getJson("/api/v1/opening-stock-batches/{$batch}/history")->json('data'))->pluck('event')->all();
        foreach (['batch_created', 'line_added', 'line_updated', 'submitted', 'reopened', 'line_removed'] as $event) {
            $this->assertContains("opening_stock.{$event}", $events);
        }
        $this->assertDatabaseMissing('opening_stock_lines', ['ulid' => $line]);
        $this->getJson("/api/v1/opening-stock-batches?filter[warehouse_id]={$id}&filter[status]=draft")->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function opening_stock_lines_are_validated(): void
    {
        $id = $this->warehouse();
        $other = $this->actingAs($this->userWithPermissions([P::CREATE]))->postJson('/api/v1/warehouses', $this->payload(['code' => 'WH-2']))->json('data.id');
        $pads = $this->product('BP-1');
        $retired = $this->product('OLD-1', 'PCS', false);
        $this->actingAs($this->userWithPermissions([P::MANAGE_LOCATIONS]));
        $foreignBin = $this->postJson("/api/v1/warehouses/{$other}/locations", ['code' => 'X', 'name' => 'X', 'type' => 'bin'])->json('data.id');

        $this->actingAs($this->userWithPermissions([P::PREPARE_OPENING_STOCK]));
        $batch = $this->postJson('/api/v1/opening-stock-batches', ['warehouse_id' => $id, 'as_of_date' => '2026-12-31'])->json('data.id');
        $url = "/api/v1/opening-stock-batches/{$batch}/lines";

        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => '1.5'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => '0'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => 5])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson($url, ['product_id' => $retired->ulid, 'quantity' => '1'])->assertStatus(422)->assertJsonValidationErrors('product_id');
        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => '1', 'location_id' => $foreignBin])->assertStatus(422)->assertJsonValidationErrors('location_id');
        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => '1', 'unit_cost' => '1.23456'])->assertStatus(422)->assertJsonValidationErrors('unit_cost');

        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => '3'])->assertCreated();
        $this->postJson($url, ['product_id' => $pads->ulid, 'quantity' => '4'])->assertStatus(422)->assertJsonValidationErrors('product_id');
    }

    #[Test]
    public function records_of_another_organization_are_not_found(): void
    {
        $foreignOrg = Organization::factory()->create();
        $branch = Branch::factory()->for($foreignOrg)->create();
        $warehouse = new Warehouse(['code' => 'F', 'name' => 'Foreign']);
        $warehouse->forceFill(['organization_id' => $foreignOrg->id, 'branch_id' => $branch->id, 'is_active' => true])->save();

        $this->actingAs($this->userWithRole(SystemRole::SuperAdmin));
        $this->getJson("/api/v1/warehouses/{$warehouse->ulid}")->assertStatus(404);
        $this->getJson("/api/v1/warehouses/{$warehouse->ulid}/locations")->assertStatus(404);
        $this->postJson('/api/v1/opening-stock-batches', ['warehouse_id' => $warehouse->ulid, 'as_of_date' => '2026-12-31'])->assertStatus(404);
    }
}
