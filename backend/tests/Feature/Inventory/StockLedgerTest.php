<?php

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Actions\ManageStockTransfers;
use App\Modules\Inventory\Actions\PostOpeningStock;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\InventoryReconciler;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\OrganizationPermissions as ORG;
use App\Modules\Products\Contracts\ProductStockGuard;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Products\ProductPermissions;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Warehouses\WarehousePermissions as WH;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

class StockLedgerTest extends TestCase
{
    use BuildsInventory;

    #[Test]
    public function posted_ledger_rows_cannot_be_changed_or_deleted(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('IMM-1');
        $this->stockIn($warehouse, $product, '2', '10');
        $movement = StockMovement::query()->firstOrFail();
        $posting = StockPosting::query()->firstOrFail();

        // Through the models.
        try {
            $movement->quantity_in = '99.0000';
            $movement->save();
            $this->fail('A movement was updated.');
        } catch (LogicException) {
        }
        try {
            $posting->delete();
            $this->fail('A posting was deleted.');
        } catch (LogicException) {
        }

        // Around the models, straight to the database (MySQL triggers).
        if (DB::getDriverName() === 'mysql' && config('erp.audit.db_triggers')) {
            foreach ([
                fn () => DB::table('stock_movements')->where('id', $movement->id)->update(['quantity_in' => 99]),
                fn () => DB::table('stock_movements')->where('id', $movement->id)->delete(),
                fn () => DB::table('stock_postings')->where('id', $posting->id)->update(['notes' => 'edited']),
                fn () => DB::table('stock_postings')->where('id', $posting->id)->delete(),
            ] as $attempt) {
                try {
                    DB::transaction($attempt);
                    $this->fail('The database allowed a ledger change.');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage());
                }
            }
        }

        // Balances can never go below zero, even through raw SQL.
        try {
            DB::transaction(fn () => DB::table('stock_balances')->update(['quantity_on_hand' => -1]));
            $this->fail('A negative balance was stored.');
        } catch (QueryException) {
        }

        $this->assertSame('2.0000', StockMovement::query()->firstOrFail()->quantity_in);
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function the_ledger_and_balances_are_filtered_and_scoped(): void
    {
        $head = $this->branch('HO');
        $outletBranch = $this->branch('OUT1');
        $main = $this->makeWarehouse('MAIN', $head);
        $bin = $this->makeLocation($main, 'A1');
        $outlet = $this->makeWarehouse('OUTW', $outletBranch);
        $filter = $this->makeProduct('OF-100', 'PCS', null, '4790000000011');
        $belt = $this->makeProduct('BELT-6PK', 'PCS');
        $this->stockIn($main, $filter, '10', '100', $bin);
        $this->stockIn($main, $belt, '4', '250');
        $this->stockIn($outlet, $filter, '3', '120');

        $this->actingAs($this->inventoryUser([INV::VIEW, INV::VIEW_LEDGER, INV::VIEW_COSTS]));
        $all = $this->getJson('/api/v1/stock-movements')->assertOk();
        $this->assertSame(3, $all->json('meta.pagination.total'));
        $this->assertSame(1, $this->getJson("/api/v1/stock-movements?filter[part_number]=of 100&filter[warehouse_id]={$main->ulid}")->assertOk()->json('meta.pagination.total'));
        $this->assertSame(2, $this->getJson('/api/v1/stock-movements?filter[barcode]=4790000000011')->json('meta.pagination.total'));
        $this->assertSame(1, $this->getJson("/api/v1/stock-movements?filter[location_id]={$bin->ulid}")->json('meta.pagination.total'));
        $this->assertSame(1, $this->getJson("/api/v1/stock-movements?filter[product_id]={$belt->ulid}")->json('meta.pagination.total'));
        $this->assertSame(3, $this->getJson('/api/v1/stock-movements?filter[movement_type]=opening_stock&filter[date_from]=2026-12-01&filter[date_to]=2026-12-01')->json('meta.pagination.total'));
        $this->assertSame(0, $this->getJson('/api/v1/stock-movements?filter[date_from]=2026-12-02')->json('meta.pagination.total'));
        $this->assertSame(3, $this->getJson('/api/v1/stock-movements?filter[reference]=OPS-')->json('meta.pagination.total'));
        $this->assertSame(1, $this->getJson('/api/v1/stock-movements?search=belt')->json('meta.pagination.total'));
        $this->getJson('/api/v1/stock-movements?filter[movement_type]=teleport')->assertStatus(422);
        $this->getJson('/api/v1/stock-movements?filter[date_from]=yesterday')->assertStatus(422);

        $movement = collect($all->json('data'))->firstWhere('warehouse.code', 'MAIN');
        $this->assertArrayNotHasKey('product_id', $movement);
        $this->assertSame(26, strlen((string) $movement['id']));
        $this->getJson("/api/v1/stock-movements/{$movement['id']}")->assertOk()->assertJsonPath('data.id', $movement['id']);

        $balances = $this->getJson("/api/v1/stock-balances?filter[product_id]={$filter->ulid}")->assertOk();
        $this->assertSame(2, $balances->json('meta.pagination.total'));
        $row = collect($balances->json('data'))->firstWhere('warehouse.code', 'MAIN');
        $this->assertSame('10.0000', $row['quantity_on_hand']);
        $this->assertSame('10.0000', $row['available_quantity']);
        // Average cost is organisation-wide: (1000 + 360) / 13.
        $this->assertSame('104.6154', $row['average_unit_cost']['amount']);

        // Without inventory.view_costs: quantities only.
        $this->actingAs($this->inventoryUser([INV::VIEW, INV::VIEW_LEDGER]));
        $this->getJson('/api/v1/stock-movements')->assertOk()
            ->assertJsonPath('data.0.unit_cost', null)
            ->assertJsonPath('data.0.total_value', null);
        $this->getJson('/api/v1/stock-balances')->assertOk()->assertJsonPath('data.0.value', null);

        // Without inventory.view_ledger: no ledger at all.
        $this->actingAs($this->inventoryUser([INV::VIEW]));
        $this->getJson('/api/v1/stock-movements')->assertStatus(403);
        $this->getJson('/api/v1/stock-postings')->assertStatus(403);
        $this->getJson('/api/v1/stock-balances')->assertOk();

        // A branch-bound user sees only their branch's warehouses.
        $this->actingAs($this->inventoryUser([INV::VIEW, INV::VIEW_LEDGER], ['branch_id' => $outletBranch->id]));
        $this->assertSame(1, $this->getJson('/api/v1/stock-movements')->json('meta.pagination.total'));
        $this->assertSame(1, $this->getJson('/api/v1/stock-balances')->json('meta.pagination.total'));
        $this->getJson("/api/v1/stock-movements/{$movement['id']}")->assertNotFound();

        // Another organisation sees nothing.
        $foreign = Organization::factory()->create();
        $this->actingAs($this->inventoryUser([INV::VIEW, INV::VIEW_LEDGER], ['organization_id' => $foreign->id]));
        $this->assertSame(0, $this->getJson('/api/v1/stock-movements')->json('meta.pagination.total'));
        $this->assertSame(0, $this->getJson('/api/v1/stock-balances')->json('meta.pagination.total'));
        $this->getJson("/api/v1/stock-movements/{$movement['id']}")->assertNotFound();
        $this->getJson('/api/v1/stock-postings/'.StockPosting::query()->firstOrFail()->ulid)->assertNotFound();
    }

    #[Test]
    public function postings_are_listed_by_source_and_type(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PST-1');
        $batch = $this->stockIn($main, $product, '5', '10');

        $this->actingAs($this->inventoryUser([INV::VIEW_LEDGER]));
        $this->getJson("/api/v1/stock-postings?filter[source_type]=opening_stock_batch&filter[source_id]={$batch->ulid}")->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.0.reference_number', $batch->reference_number);
        $this->assertSame(0, $this->getJson('/api/v1/stock-postings?filter[posting_type]=adjustment')->json('meta.pagination.total'));
    }

    #[Test]
    public function decimal_quantities_follow_the_unit_and_never_use_floats(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $oil = $this->makeProduct('OIL-DEC', 'L');
        $this->stockIn($main, $oil, '0.3333', '3');
        $this->stockIn($this->makeWarehouse('SEC'), $oil, '0.6667', '4.5');
        $this->assertSame(['quantity' => '1.0000', 'value' => '4.0001'], $this->pool($oil)); // 0.9999 + 3.00015 rounded HALF_UP to 3.0002

        $pieces = $this->makeProduct('PCS-DEC');
        $batch = $this->submittedBatch($main, [[$pieces, '1.5', '10']]);
        try {
            app(PostOpeningStock::class)->post($this->poster(), $batch);
            $this->fail('A fractional quantity was posted for a whole-number unit.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('QUANTITY_INVALID', $e->errorCode);
        }
        $this->assertSame('0.0000', $this->onHand($pieces, $main));
    }

    #[Test]
    public function master_data_changes_that_would_break_the_ledger_are_refused(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $bin = $this->makeLocation($main, 'B1');
        $empty = $this->makeLocation($main, 'B2');
        $product = $this->makeProduct('MD-1', 'L');
        $this->stockIn($main, $product, '5', '10', $bin);

        try {
            app(ProductStockGuard::class)->assertUnitChangeAllowed($product);
            $this->fail('The unit of a stocked product could be changed.');
        } catch (BusinessRuleViolation $e) {
            $this->assertSame('UNIT_LOCKED_BY_STOCK', $e->errorCode);
        }
        app(ProductStockGuard::class)->assertUnitChangeAllowed($this->makeProduct('MD-2', 'L')); // no movements yet: allowed

        $this->actingAs($this->userWithPermissions([
            ProductPermissions::MANAGE_CATALOG, WH::VIEW, WH::UPDATE, WH::CHANGE_STATUS, WH::MANAGE_LOCATIONS,
        ]));
        $litre = UnitOfMeasure::query()->where('code', 'L')->firstOrFail();
        $this->putJson("/api/v1/units-of-measure/{$litre->ulid}", ['code' => 'L', 'name' => 'Litre', 'allows_decimal' => false])
            ->assertStatus(422)->assertJsonPath('code', 'UNIT_LOCKED_BY_STOCK');
        $this->putJson("/api/v1/units-of-measure/{$litre->ulid}", ['code' => 'L', 'name' => 'Litre', 'allows_decimal' => true])->assertOk();

        $this->postJson("/api/v1/warehouses/{$main->ulid}/deactivate")->assertStatus(422)->assertJsonPath('code', 'WAREHOUSE_HAS_STOCK');
        $this->putJson("/api/v1/warehouses/{$main->ulid}", ['code' => 'MAIN', 'name' => 'Main', 'branch_id' => $this->branch('OUT1')->ulid])
            ->assertStatus(422)->assertJsonPath('code', 'WAREHOUSE_BRANCH_LOCKED_BY_STOCK');
        $this->putJson("/api/v1/warehouses/{$main->ulid}/locations/{$bin->ulid}", ['code' => 'B1', 'name' => 'Bin', 'type' => 'bin', 'is_active' => false])
            ->assertStatus(422)->assertJsonPath('code', 'LOCATION_HAS_STOCK');
        $this->putJson("/api/v1/warehouses/{$main->ulid}/locations/{$empty->ulid}", ['code' => 'B2', 'name' => 'Bin', 'type' => 'bin', 'is_active' => false])
            ->assertOk();

        // A warehouse expecting stock from an open transfer cannot be deactivated either.
        $other = $this->makeWarehouse('SEC');
        $transfers = app(ManageStockTransfers::class);
        $user = $this->inventoryUser([INV::TRANSFERS_CREATE]);
        $transfer = $transfers->create($user, $main, $other, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), null);
        $transfers->addLine($transfer, ['product_id' => $product->ulid, 'source_location_id' => $bin->ulid, 'quantity' => '1']);
        $transfers->submit($user, $transfer);
        $transfers->approve($user, $transfer);
        $this->postJson("/api/v1/warehouses/{$other->ulid}/deactivate")->assertStatus(422)->assertJsonPath('code', 'WAREHOUSE_HAS_STOCK');
        $transfers->cancel($user, $transfer, null);
        $this->postJson("/api/v1/warehouses/{$other->ulid}/deactivate")->assertOk();
    }

    #[Test]
    public function negative_stock_cannot_be_switched_on(): void
    {
        $this->actingAs($this->userWithPermissions([ORG::SETTINGS_VIEW, ORG::SETTINGS_UPDATE]));
        $this->putJson('/api/v1/organization/settings', ['settings' => ['inventory.allow_negative_stock' => true]])
            ->assertStatus(422)->assertJsonValidationErrors('settings.inventory.allow_negative_stock');
        $this->putJson('/api/v1/organization/settings', ['settings' => ['inventory.allow_negative_stock' => false]])->assertOk();
    }

    #[Test]
    public function the_reconciliation_command_reports_drift(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('RC-1');
        $this->stockIn($main, $product, '5', '10');
        $adjustments = app(ManageStockAdjustments::class);
        $creator = $this->inventoryUser([INV::ADJUSTMENTS_CREATE]);
        $adjustment = $adjustments->create($creator, $main, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), AdjustmentReason::Damaged, null);
        $adjustments->addLine($adjustment, ['product_id' => $product->ulid, 'direction' => 'decrease', 'quantity' => '2']);
        $adjustments->submit($creator, $adjustment);
        $adjustments->approve($this->inventoryUser([INV::ADJUSTMENTS_APPROVE]), $adjustment);

        $this->artisan('erp:inventory-reconcile')->assertExitCode(0);

        // Simulate drift a bug or manual SQL could cause.
        StockBalance::query()->where('product_id', $product->id)->update(['quantity_on_hand' => '4.0000']);
        ProductCostPool::query()->where('product_id', $product->id)->update(['total_value' => '1.0000']);
        $checks = array_column(app(InventoryReconciler::class)->check($this->organization()->id), 'check');
        $this->assertContains('balance_vs_ledger', $checks);
        $this->assertContains('pool_vs_ledger', $checks);
        $this->artisan('erp:inventory-reconcile')->assertExitCode(1);
    }

    #[Test]
    public function the_dashboard_summarises_stock_and_open_work(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('DB-1');
        $this->stockIn($main, $product, '4', '25');

        $this->actingAs($this->inventoryUser([INV::VIEW, INV::VIEW_COSTS]));
        $this->getJson('/api/v1/inventory/summary')->assertOk()
            ->assertJsonPath('data.products_in_stock', 1)
            ->assertJsonPath('data.total_value.amount', '100.0000')
            ->assertJsonPath('data.warehouses.0.code', 'MAIN');

        $this->actingAs($this->inventoryUser([INV::VIEW]));
        $this->getJson('/api/v1/inventory/summary')->assertOk()->assertJsonPath('data.total_value', null);

        $this->actingAs($this->inventoryUser([]));
        $this->getJson('/api/v1/inventory/summary')->assertForbidden();
    }
}
