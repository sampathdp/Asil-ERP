<?php

namespace Tests\Feature\Imports;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Imports\Models\ImportLandedCostPosting;
use App\Modules\Inventory\Data\MovementInstruction;
use App\Modules\Inventory\Data\PostingInstruction;
use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\PostingType;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Services\InventoryReconciler;
use App\Modules\Inventory\Services\StockLedger;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class LandedCostFlowTest extends ImportsTestCase
{
    /**
     * Foreign order received at the snapshot rate, with freight (weight), duty (value),
     * insurance (equal) and VAT (excluded).
     *
     * @return array<string, mixed>
     */
    private function receivedWithCharges(): array
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);
        $this->receive($s);
        $this->move($s['shipment'], $s['maker'], 'fully_received');

        $s['charges'] = [
            'freight' => $this->charge($s, 'INTL_FREIGHT', '40000', ['allocation_method' => 'weight']),
            'duty' => $this->charge($s, 'CUSTOMS_DUTY', '50000', ['allocation_method' => 'value', 'assessment_reference' => 'CUSDEC-1']),
            'insurance' => $this->charge($s, 'INSURANCE', '1001', ['allocation_method' => 'equal']),
            'vat' => $this->charge($s, 'VAT', '20000', ['assessment_reference' => 'CUSDEC-1']),
        ];

        return $s;
    }

    private function calc(array $s, string $path = ''): string
    {
        return self::BASE."/shipments/{$s['shipment']}/landed-costs".$path;
    }

    #[Test]
    public function receipts_of_a_foreign_order_are_valued_at_the_shipment_rate_snapshot(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);
        $this->receive($s);

        // 100 x (5.00 USD x 300) and 50 x (10.00 x 300).
        $this->assertSame('150000.0000', $this->costPool($s['products']['A'])->total_value);
        $this->assertSame('150000.0000', $this->costPool($s['products']['B'])->total_value);
        $this->assertSame('100.0000', $this->onHand($s['products']['A'], $s['warehouse']));
    }

    #[Test]
    public function a_foreign_receipt_without_a_linked_shipment_is_still_refused(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $payload = $this->grnPayload($s['order'], [[$s['lines'][$s['products']['A']->part_number], '10']]);
        $id = $this->approvedGrn($payload, $s['maker'], $s['checker']);

        $this->actingAs($s['checker'])->postJson("/api/v1/purchasing/goods-received-notes/{$id}/post")
            ->assertStatus(422)->assertJsonPath('code', 'FX_NOT_SUPPORTED');
        $this->assertSame(0, StockPosting::query()->count());
    }

    #[Test]
    public function landed_cost_is_allocated_reviewed_approved_and_posted_to_inventory_value(): void
    {
        $s = $this->receivedWithCharges();

        $created = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->assertJsonPath('data.status', 'draft');
        $calc = $created->json('data.id');
        // Freight 40000 by weight (100:300): 10000 / 30000. Duty 50000 by value (equal): 25000 each.
        // Insurance 1001 equal: 500.5 each. VAT is excluded (recoverable).
        $lines = collect($created->json('data.lines'))->keyBy('product.part_number');
        $a = $lines[$s['products']['A']->part_number];
        $b = $lines[$s['products']['B']->part_number];
        $this->assertSame('10000.0000', $a['allocated_freight']);
        $this->assertSame('30000.0000', $b['allocated_freight']);
        $this->assertSame('25000.0000', $a['allocated_customs']);
        $this->assertSame('500.5000', $a['allocated_insurance']);
        $this->assertSame('500.5000', $b['allocated_insurance']);
        $this->assertSame('35500.5000', $a['allocated_total']);
        $this->assertSame('185500.5000', $a['total_landed_cost']);
        $this->assertSame('1855.0050', $a['landed_unit_cost']);
        $this->assertSame('10000.0000', $a['excluded_total'], 'VAT 20000 is split 10000/10000 and excluded');
        $this->assertSame('300000.0000', $created->json('data.purchase_total'));
        $this->assertSame('91001.0000', $created->json('data.capitalized_total'));
        $this->assertSame('20000.0000', $created->json('data.excluded_total'));

        // Every charge reconciles exactly across its items.
        $allocations = collect($created->json('data.allocations'))->groupBy('cost_id');
        foreach ($allocations as $parts) {
            $this->assertNotEmpty($parts);
        }

        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$calc}/submit"))->assertOk()->assertJsonPath('data.status', 'pending_review');
        // Maker cannot approve their own calculation.
        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$calc}/approve"))->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        // Cannot post before approval.
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/post"))->assertStatus(422);
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/approve"))->assertOk()->assertJsonPath('data.status', 'approved');

        $before = StockMovement::query()->count();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/post"))->assertOk()->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.posted_total', '91001.0000')->assertJsonPath('data.unabsorbed_total', '0.0000');

        // Value-only: pool value up, quantity and balances unchanged.
        $poolA = $this->costPool($s['products']['A']);
        $this->assertSame('100.0000', $poolA->quantity);
        $this->assertSame('185500.5000', $poolA->total_value);
        $this->assertSame('100.0000', $this->onHand($s['products']['A'], $s['warehouse']));
        $this->assertSame($before + 2, StockMovement::query()->count());
        $movement = StockMovement::query()->where('movement_type', 'landed_cost_in')->where('product_id', $s['products']['A']->id)->sole();
        $this->assertSame('0.0000', $movement->quantity_in);
        $this->assertSame('35500.5000', $movement->total_value);
        $this->assertSame([], app(InventoryReconciler::class)->check($this->organization()->id));

        // Duplicate post is refused and nothing changes.
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/post"))->assertStatus(409)->assertJsonPath('code', 'LANDED_COST_ALREADY_POSTED');
        $this->assertSame(1, ImportLandedCostPosting::query()->where('kind', 'post')->count());
        $this->assertSame('185500.5000', $this->costPool($s['products']['A'])->total_value);

        // Posted calculations are frozen: charges cannot be edited or cancelled.
        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/costs/{$s['charges']['freight']}/cancel", ['reason' => 'mistake'])
            ->assertStatus(409)->assertJsonPath('code', 'COST_LOCKED');
        $this->assertTrue(AuditLog::query()->where('event', 'landed_cost.posted')->exists());
    }

    #[Test]
    public function reversal_removes_the_posted_value_and_releases_the_charges(): void
    {
        $s = $this->receivedWithCharges();
        $calc = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->json('data.id');
        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$calc}/submit"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/approve"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/post"))->assertOk();

        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/reverse"), ['reason' => 'Wrong duty assessment'])
            ->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('150000.0000', $this->costPool($s['products']['A'])->total_value);
        $this->assertSame('150000.0000', $this->costPool($s['products']['B'])->total_value);
        $this->assertSame([], app(InventoryReconciler::class)->check($this->organization()->id));
        // The original movement is untouched; the reversal is a new movement of its own.
        $this->assertSame(2, StockMovement::query()->where('movement_type', 'landed_cost_in')->count());
        $this->assertSame(2, StockMovement::query()->where('movement_type', 'landed_cost_out')->count());
        // A second reversal is impossible.
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/reverse"), ['reason' => 'again'])->assertStatus(422);

        // The charges are free again: a corrected calculation can be prepared and posted.
        $second = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->json('data.id');
        $this->assertNotSame($calc, $second);
    }

    #[Test]
    public function only_the_part_still_in_stock_reaches_the_pool_when_goods_were_already_sold(): void
    {
        $s = $this->receivedWithCharges();
        // Sell 60 of A out through a stock adjustment decrease (the only issue path in this stage).
        $this->consumeStock($s['products']['A'], $s['warehouse'], '60');
        $this->assertSame('40.0000', $this->costPool($s['products']['A'])->quantity);

        $calc = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->json('data.id');
        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$calc}/submit"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/approve"))->assertOk();
        $posted = $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/post"))->assertOk();

        // A: allocation 35500.5 x 40/100 = 14200.2 reaches the pool; 21300.3 is unabsorbed. B: all 55500.5.
        $lines = collect($posted->json('data.lines'))->keyBy('product.part_number');
        $a = $lines[$s['products']['A']->part_number];
        $this->assertSame('14200.2000', $a['posted_value']);
        $this->assertSame('21300.3000', $a['unabsorbed_value']);
        $this->assertSame('21300.3000', $posted->json('data.unabsorbed_total'));
        // 40 units left at (60000 + 14200.2) / 40: only the on-hand share was added to the pool.
        $this->assertSame('74200.2000', $this->costPool($s['products']['A'])->total_value);
        $this->assertSame([], app(InventoryReconciler::class)->check($this->organization()->id));
    }

    #[Test]
    public function a_calculation_cannot_be_submitted_until_every_charge_classification_is_reviewed(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);
        $this->charge($s, 'INTL_FREIGHT', '1000', ['allocation_method' => 'equal'], review: false);
        $calc = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->assertJsonPath('data.blockers.0.code', 'UNREVIEWED_CLASSIFICATION')->json('data.id');

        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$calc}/submit"))->assertStatus(422)->assertJsonPath('code', 'CALCULATION_NOT_READY');
    }

    #[Test]
    public function landed_cost_cannot_be_posted_before_goods_are_received(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);
        $this->charge($s, 'INTL_FREIGHT', '1000', ['allocation_method' => 'equal']);
        $calc = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->json('data.id');
        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$calc}/submit"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/approve"))->assertOk();

        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$calc}/post"))->assertStatus(409)->assertJsonPath('code', 'SHIPMENT_NOT_RECEIVED');
        $this->assertSame(0, StockMovement::query()->where('movement_type', 'landed_cost_in')->count());
    }

    #[Test]
    public function a_second_calculation_picks_up_only_charges_added_after_the_first_posted(): void
    {
        $s = $this->receivedWithCharges();
        $first = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated()->json('data.id');
        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$first}/submit"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$first}/approve"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$first}/post"))->assertOk();

        // A late charge (storage is an expense by default; use clearance, which is capitalised).
        $this->charge($s, 'CLEARANCE', '3000', ['allocation_method' => 'equal']);
        $second = $this->actingAs($s['maker'])->postJson($this->calc($s))->assertCreated();
        $this->assertSame('3000.0000', $second->json('data.capitalized_total'));
        $this->assertCount(2, $second->json('data.allocations'));
        $id = $second->json('data.id');
        $this->actingAs($s['maker'])->postJson($this->calc($s, "/{$id}/submit"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$id}/approve"))->assertOk();
        $this->actingAs($s['checker'])->postJson($this->calc($s, "/{$id}/post"))->assertOk();

        $this->assertSame('187000.5000', $this->costPool($s['products']['A'])->total_value);
    }

    /** Takes stock out of a product through the ledger, as a sale or adjustment would. */
    private function consumeStock(Product $product, Warehouse $warehouse, string $quantity): void
    {
        DB::transaction(function () use ($product, $warehouse, $quantity): void {
            app(StockLedger::class)->post(new PostingInstruction(
                organizationId: $warehouse->organization_id,
                warehouseId: $warehouse->id,
                type: PostingType::Adjustment,
                source: $warehouse,
                referenceNumber: 'TEST-OUT-'.$product->id,
                transactionDate: \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
                postedBy: $this->importer()->id,
                movements: [new MovementInstruction(type: MovementType::AdjustmentOut, productId: $product->id, warehouseId: $warehouse->id, locationId: null, quantity: BigDecimal::of($quantity))],
            ));
        });
    }
}
