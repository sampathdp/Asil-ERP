<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Inventory\Models\StockAdjustment;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

class StockAdjustmentTest extends TestCase
{
    use BuildsInventory;

    private const PREPARE = [INV::ADJUSTMENTS_VIEW, INV::ADJUSTMENTS_CREATE, INV::VIEW_COSTS];

    private const APPROVE = [INV::ADJUSTMENTS_VIEW, INV::ADJUSTMENTS_APPROVE, INV::VIEW_COSTS, INV::REVERSE];

    #[Test]
    public function an_adjustment_is_prepared_submitted_and_posted_on_approval_at_the_average_cost(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $second = $this->makeWarehouse('SEC');
        $pads = $this->makeProduct('PAD-1');
        $this->stockIn($main, $pads, '10', '100');
        $this->stockIn($second, $pads, '10', '130'); // pool: 20 units worth 2300.0000, average 115
        $oil = $this->makeProduct('OIL-1', 'L');
        $this->stockIn($main, $oil, '20', '40');

        $preparer = $this->inventoryUser(self::PREPARE);
        $this->actingAs($preparer);
        $created = $this->withHeader('Idempotency-Key', $this->key())->postJson('/api/v1/stock-adjustments', [
            'warehouse_id' => $main->ulid,
            'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'reason' => 'count_variance',
            'notes' => 'Cycle count',
        ])->assertCreated()->assertJsonPath('data.status', 'draft');
        $id = (string) $created->json('data.id');
        $this->assertMatchesRegularExpression('/^ADJ-\d{4}-\d{5}$/', (string) $created->json('data.number'));

        // Unit cost on an increase is ignored when the product has stock (B7).
        $this->withHeader('Idempotency-Key', $this->key())->postJson("/api/v1/stock-adjustments/{$id}/lines", [
            'product_id' => $pads->ulid, 'direction' => 'increase', 'quantity' => '2', 'unit_cost' => '999',
        ])->assertCreated();
        $this->withHeader('Idempotency-Key', $this->key())->postJson("/api/v1/stock-adjustments/{$id}/lines", [
            'product_id' => $oil->ulid, 'direction' => 'decrease', 'quantity' => '2.5',
        ])->assertCreated();
        $this->postJson("/api/v1/stock-adjustments/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');

        // The creator cannot approve their own adjustment, even with the permission.
        $preparer->givePermissionTo(INV::ADJUSTMENTS_APPROVE);
        $this->flushHeaders();
        $this->postJson("/api/v1/stock-adjustments/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');

        $this->actingAs($this->inventoryUser(self::APPROVE));
        $this->withHeader('Idempotency-Key', $this->key())->postJson("/api/v1/stock-adjustments/{$id}/approve")
            ->assertOk()->assertJsonPath('data.status', 'posted');

        $this->assertSame('12.0000', $this->onHand($pads, $main));
        $this->assertSame(['quantity' => '22.0000', 'value' => '2530.0000'], $this->pool($pads)); // +2 x 115
        $this->assertSame('17.5000', $this->onHand($oil, $main));
        $this->assertSame(['quantity' => '17.5000', 'value' => '700.0000'], $this->pool($oil));

        $adjustment = StockAdjustment::query()->where('ulid', $id)->firstOrFail();
        $posting = StockPosting::query()->findOrFail($adjustment->stock_posting_id);
        $this->assertSame($adjustment->number, $posting->reference_number);
        $in = StockMovement::query()->where('stock_posting_id', $posting->id)->where('product_id', $pads->id)->firstOrFail();
        $this->assertSame('adjustment_in', $in->movement_type->value);
        $this->assertSame('115.0000', $in->unit_cost);
        $this->assertSame('22.0000', $in->pool_quantity_after);
        $this->assertSame('12.0000', $in->balance_quantity_after);

        $this->getJson("/api/v1/stock-adjustments/{$id}")->assertOk()
            ->assertJsonPath('data.posting.reference_number', $adjustment->number)
            ->assertJsonPath('data.approved_by.id', auth()->user()?->ulid);
        $this->flushHeaders();
        $this->postJson("/api/v1/stock-adjustments/{$id}/approve")->assertStatus(422)->assertJsonPath('code', 'ADJUSTMENT_ALREADY_POSTED');
        foreach (['stock_adjustment.created', 'stock_adjustment.line_added', 'stock_adjustment.submitted', 'stock_adjustment.approved'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => $event, 'auditable_ulid' => $id]);
        }
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function a_failing_line_rolls_the_whole_adjustment_back(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $plenty = $this->makeProduct('OK-1');
        $scarce = $this->makeProduct('LOW-1');
        $this->stockIn($main, $plenty, '10', '10');
        $this->stockIn($main, $scarce, '3', '10');

        $adjustment = $this->submitted($main, [
            [$plenty, 'increase', '5'],
            [$scarce, 'decrease', '4'],
        ]);
        $this->actingAs($this->inventoryUser(self::APPROVE));
        $response = $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/approve")
            ->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertArrayHasKey('lines.1.quantity', $response->json('errors'));

        $this->assertSame('10.0000', $this->onHand($plenty, $main));
        $this->assertSame('3.0000', $this->onHand($scarce, $main));
        $this->assertSame(['quantity' => '10.0000', 'value' => '100.0000'], $this->pool($plenty));
        $this->assertSame(0, StockPosting::query()->where('posting_type', 'adjustment')->count());
        $this->assertSame(0, StockMovement::query()->where('movement_type', 'adjustment_in')->count());
        $this->assertSame('submitted', $adjustment->fresh()?->status->value);
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function an_increase_for_a_product_without_stock_needs_a_unit_cost(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $found = $this->makeProduct('NEW-1');
        $adjustment = $this->submitted($main, [[$found, 'increase', '4']], 'found');

        $this->actingAs($this->inventoryUser(self::APPROVE));
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/approve")
            ->assertStatus(422)->assertJsonPath('code', 'ADJUSTMENT_COST_REQUIRED');

        $priced = $this->submitted($main, [[$found, 'increase', '4', '12.5']], 'found');
        $this->postJson("/api/v1/stock-adjustments/{$priced->ulid}/approve")->assertOk();
        $this->assertSame(['quantity' => '4.0000', 'value' => '50.0000'], $this->pool($found));
    }

    #[Test]
    public function lines_are_validated_for_quantity_unit_and_reason(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $pieces = $this->makeProduct('PCS-1');
        $this->actingAs($this->inventoryUser(self::PREPARE));

        $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $main->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'reason' => 'other'])
            ->assertStatus(422)->assertJsonValidationErrors('notes');
        $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $main->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->addDay()->toDateString(), 'reason' => 'lost_or_stolen'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_DATE_IN_FUTURE');
        $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $main->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'reason' => 'shrinkage'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $id = (string) $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $main->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'reason' => 'damaged'])
            ->assertCreated()->json('data.id');

        $line = fn (array $data) => $this->postJson("/api/v1/stock-adjustments/{$id}/lines", $data + ['product_id' => $pieces->ulid, 'direction' => 'decrease']);
        $line(['quantity' => '1.5'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $line(['quantity' => '0'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $line(['quantity' => '-2'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $line(['quantity' => '1.23456'])->assertStatus(422)->assertJsonValidationErrors('quantity');
        $line(['quantity' => '1', 'unit_cost' => '10'])->assertStatus(422)->assertJsonValidationErrors('unit_cost');
        $line(['quantity' => '2'])->assertCreated()->assertJsonPath('data.quantity', '2.0000');
        $line(['quantity' => '3'])->assertStatus(422)->assertJsonValidationErrors('product_id');

        $this->postJson("/api/v1/stock-adjustments/{$id}/submit")->assertOk();
        $line(['quantity' => '1', 'location_id' => null])->assertStatus(422)->assertJsonPath('code', 'ADJUSTMENT_LOCKED');
    }

    #[Test]
    public function a_rejected_adjustment_can_be_corrected_and_resubmitted_or_cancelled(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('RJ-1');
        $this->stockIn($main, $product, '5', '10');
        $adjustment = $this->submitted($main, [[$product, 'decrease', '1']]);

        $this->actingAs($this->inventoryUser(self::APPROVE));
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/reject", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/reject", ['reason' => 'Recount bin'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.status_reason', 'Recount bin');

        $creator = User::query()->findOrFail($adjustment->created_by);
        $this->actingAs($creator);
        $line = $adjustment->lines()->firstOrFail();
        $this->putJson("/api/v1/stock-adjustments/{$adjustment->ulid}/lines/{$line->ulid}", ['product_id' => $product->ulid, 'direction' => 'decrease', 'quantity' => '2'])
            ->assertOk();
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/cancel", ['reason' => 'Not needed'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/submit")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

        $this->assertSame('5.0000', $this->onHand($product, $main));
        $this->getJson("/api/v1/stock-adjustments/{$adjustment->ulid}/history")->assertOk();
    }

    #[Test]
    public function a_posted_adjustment_is_reversed_with_an_opposite_posting(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('RV-1');
        $this->stockIn($main, $product, '10', '10'); // 10 @ 10
        $decrease = $this->posted($main, [[$product, 'decrease', '4']]); // out 40, pool 6 / 60

        // More stock arrives at a different cost: pool 16 / 260.
        $other = $this->makeWarehouse('OTHER');
        $this->stockIn($other, $product, '10', '20');

        $this->actingAs($this->inventoryUser(self::APPROVE));
        $this->postJson("/api/v1/stock-adjustments/{$decrease->ulid}/reverse", ['reason' => 'Bin was miscounted'])
            ->assertOk()->assertJsonPath('data.status', 'reversed')
            ->assertJsonPath('data.reversal_posting.reference_number', fn ($value) => str_starts_with((string) $value, 'REV-'));
        // An outbound reversal re-enters at the original value (B12).
        $this->assertSame('10.0000', $this->onHand($product, $main));
        $this->assertSame(['quantity' => '20.0000', 'value' => '300.0000'], $this->pool($product));

        $this->postJson("/api/v1/stock-adjustments/{$decrease->ulid}/reverse", ['reason' => 'Again'])
            ->assertStatus(422)->assertJsonPath('code', 'ALREADY_REVERSED');

        // An inbound reversal leaves at the current average.
        $increase = $this->posted($main, [[$product, 'increase', '5']]); // in at 15: pool 25 / 375
        $this->postJson("/api/v1/stock-adjustments/{$increase->ulid}/reverse", ['reason' => 'Duplicate entry'])->assertOk();
        $this->assertSame(['quantity' => '20.0000', 'value' => '300.0000'], $this->pool($product));

        $reversals = StockMovement::query()->whereIn('movement_type', ['reversal_in', 'reversal_out'])->orderBy('id')->get();
        $this->assertSame(['reversal_in', 'reversal_out'], $reversals->map(fn (StockMovement $m) => $m->movement_type->value)->all());
        $this->assertNotNull($reversals[0]->reverses_movement_id);
        $this->assertLedgerReconciles();

        // Drafts and submitted documents are not reversible.
        $draft = $this->submitted($main, [[$product, 'decrease', '1']]);
        $this->postJson("/api/v1/stock-adjustments/{$draft->ulid}/reverse", ['reason' => 'Not posted yet'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    }

    #[Test]
    public function inactive_products_can_only_be_adjusted_down(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('INA-1');
        $this->stockIn($main, $product, '6', '10');
        $increase = $this->submitted($main, [[$product, 'increase', '1']]);
        $product->forceFill(['is_active' => false])->save();

        $this->actingAs($this->inventoryUser(self::APPROVE));
        $this->postJson("/api/v1/stock-adjustments/{$increase->ulid}/approve")
            ->assertStatus(422)->assertJsonPath('code', 'MASTER_DATA_INACTIVE');

        $decrease = $this->submitted($main, [[$product, 'decrease', '6']], 'expired');
        $this->postJson("/api/v1/stock-adjustments/{$decrease->ulid}/approve")->assertOk();
        $this->assertSame('0.0000', $this->onHand($product, $main));
        $this->assertSame(['quantity' => '0.0000', 'value' => '0.0000'], $this->pool($product));
    }

    #[Test]
    public function permissions_branch_scope_and_cost_visibility_are_enforced(): void
    {
        $head = $this->makeWarehouse('MAIN');
        $outlet = $this->branch('OUT1');
        $outletStore = $this->makeWarehouse('OUTW', $outlet);
        $product = $this->makeProduct('SEC-1');
        $this->stockIn($head, $product, '5', '10');
        $adjustment = $this->submitted($head, [[$product, 'increase', '1', '12']]);

        // Viewing without the view permission.
        $this->actingAs($this->inventoryUser([INV::VIEW]));
        $this->getJson('/api/v1/stock-adjustments')->assertStatus(403);
        $this->getJson("/api/v1/stock-adjustments/{$adjustment->ulid}")->assertStatus(403);

        // A viewer without inventory.view_costs sees quantities but no costs.
        $this->actingAs($this->inventoryUser([INV::ADJUSTMENTS_VIEW]));
        $this->getJson("/api/v1/stock-adjustments/{$adjustment->ulid}")->assertOk()
            ->assertJsonPath('data.lines.0.quantity', '1.0000')
            ->assertJsonPath('data.lines.0.unit_cost', null);
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/approve")->assertStatus(403);

        // A user bound to another branch neither sees nor approves head-office documents.
        $outletUser = $this->inventoryUser(self::APPROVE, ['branch_id' => $outlet->id]);
        $this->actingAs($outletUser);
        $this->getJson("/api/v1/stock-adjustments/{$adjustment->ulid}")->assertStatus(404);
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/approve")->assertStatus(404);
        $this->assertSame([], array_column($this->getJson('/api/v1/stock-adjustments')->assertOk()->json('data'), 'id'));
        $this->actingAs($this->inventoryUser(self::PREPARE, ['branch_id' => $outlet->id]));
        $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $head->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'reason' => 'damaged'])
            ->assertStatus(422)->assertJsonValidationErrors('warehouse_id');
        $this->postJson('/api/v1/stock-adjustments', ['warehouse_id' => $outletStore->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'reason' => 'damaged'])
            ->assertCreated();

        // Another organisation sees nothing.
        $foreign = Organization::factory()->create();
        $this->actingAs($this->inventoryUser(self::APPROVE, ['organization_id' => $foreign->id]));
        $this->getJson("/api/v1/stock-adjustments/{$adjustment->ulid}")->assertStatus(404);
        $this->postJson("/api/v1/stock-adjustments/{$adjustment->ulid}/approve")->assertStatus(404);

        $this->assertSame('5.0000', $this->onHand($product, $head));
    }

    /**
     * @param  list<array{0: Product, 1: string, 2: string, 3?: string}>  $lines  product, direction, quantity, unit cost
     */
    private function submitted(Warehouse $warehouse, array $lines, string $reason = 'count_variance'): StockAdjustment
    {
        $actions = app(ManageStockAdjustments::class);
        $creator = $this->inventoryUser(self::PREPARE, ['organization_id' => $warehouse->organization_id]);
        $adjustment = $actions->create($creator, $warehouse, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), AdjustmentReason::from($reason), null);
        foreach ($lines as $line) {
            $actions->addLine($adjustment, [
                'product_id' => $line[0]->ulid,
                'direction' => $line[1],
                'quantity' => $line[2],
                'unit_cost' => $line[3] ?? null,
            ]);
        }

        return $actions->submit($creator, $adjustment);
    }

    /**
     * @param  list<array{0: Product, 1: string, 2: string, 3?: string}>  $lines
     */
    private function posted(Warehouse $warehouse, array $lines): StockAdjustment
    {
        $adjustment = $this->submitted($warehouse, $lines);

        return app(ManageStockAdjustments::class)
            ->approve($this->inventoryUser(self::APPROVE, ['organization_id' => $warehouse->organization_id]), $adjustment);
    }
}
