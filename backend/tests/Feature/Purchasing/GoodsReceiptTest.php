<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Organization\Models\OrganizationSetting;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Warehouses\Models\Warehouse;
use PHPUnit\Framework\Attributes\Test;

class GoodsReceiptTest extends PurchasingTestCase
{
    private const GRN = '/api/v1/purchasing/goods-received-notes';

    private const PO = '/api/v1/purchasing/purchase-orders';

    /** @return array{0: string, 1: array<string, string>, 2: User, 3: User, 4: Warehouse, 5: array<string, Product>} */
    private function scenario(?string $currency = null): array
    {
        $supplier = $this->activeSupplier($currency);
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->makeProduct('GRN-A');
        $b = $this->makeProduct('GRN-B');
        [$order, $maker, $checker] = $this->approvedOrder($supplier, $warehouse, [[$a, '100', '10.00'], [$b, '50', '20.00']]);

        return [$order, $this->lineIds($order, $maker), $maker, $checker, $warehouse, ['A' => $a, 'B' => $b]];
    }

    private function receive(string $order, array $lines, $maker, $checker, array $overrides = []): string
    {
        $id = $this->approvedGrn($this->grnPayload($order, $lines, $overrides), $maker, $checker);
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted');

        return $id;
    }

    #[Test]
    public function partial_then_full_receiving_updates_stock_and_the_order_through_the_ledger(): void
    {
        [$order, $lines, $maker, $checker, $warehouse, $p] = $this->scenario();

        // Draft / submitted / approved receipts change nothing.
        $id = $this->approvedGrn($this->grnPayload($order, [[$lines['GRN-A'], '60'], [$lines['GRN-B'], '20']]), $maker, $checker);
        $this->assertSame(0, StockPosting::query()->count());
        $this->assertSame('0.0000', $this->onHand($p['A'], $warehouse));

        $this->actingAs($checker)->postJson(self::GRN."/{$id}/post")->assertOk();
        $this->assertSame('60.0000', $this->onHand($p['A'], $warehouse));
        $this->assertSame('20.0000', $this->onHand($p['B'], $warehouse));
        $posting = StockPosting::query()->sole();
        $this->assertSame('purchase_receipt', $posting->posting_type->value);
        $this->assertSame('goods_received_note', $posting->source_type);
        $this->assertSame(2, StockMovement::query()->count());
        $this->assertSame('600.0000', ProductCostPool::query()->where('product_id', $p['A']->id)->sole()->total_value);

        $this->actingAs($maker)->getJson(self::PO."/{$order}")->assertJsonPath('data.status', 'partially_received')
            ->assertJsonPath('data.lines.0.quantity_received', '60.0000')->assertJsonPath('data.lines.0.quantity_outstanding', '40.0000');

        $this->receive($order, [[$lines['GRN-A'], '40'], [$lines['GRN-B'], '30']], $maker, $checker);
        $this->assertSame('100.0000', $this->onHand($p['A'], $warehouse));
        $this->actingAs($maker)->getJson(self::PO."/{$order}")->assertJsonPath('data.status', 'fully_received');

        // Nothing more can be received.
        $this->actingAs($maker)->postJson(self::GRN, $this->grnPayload($order, [[$lines['GRN-A'], '1']]))->assertStatus(409)->assertJsonPath('code', 'PURCHASE_ORDER_NOT_RECEIVABLE');
    }

    #[Test]
    public function over_receipt_is_refused_and_rejected_or_damaged_goods_never_become_stock(): void
    {
        [$order, $lines, $maker, $checker, $warehouse, $p] = $this->scenario();

        $this->actingAs($maker)->postJson(self::GRN, $this->grnPayload($order, [[$lines['GRN-A'], '101']]))
            ->assertStatus(422)->assertJsonPath('code', 'OVER_RECEIPT');
        // Rejected goods need a note.
        $payload = $this->grnPayload($order, [[$lines['GRN-A'], '8', '1', '1']]);
        $payload['lines'][0]['inspection_notes'] = null;
        $this->actingAs($maker)->postJson(self::GRN, $payload)->assertStatus(422);

        $this->receive($order, [[$lines['GRN-A'], '8', '1', '1']], $maker, $checker);
        $this->assertSame('8.0000', $this->onHand($p['A'], $warehouse));
        $this->actingAs($maker)->getJson(self::PO."/{$order}")
            ->assertJsonPath('data.lines.0.quantity_received', '8.0000')->assertJsonPath('data.lines.0.quantity_rejected', '2.0000')
            ->assertJsonPath('data.lines.0.quantity_outstanding', '92.0000');
        $this->assertSame(1, StockMovement::query()->count());
    }

    #[Test]
    public function the_over_receipt_allowance_is_a_setting(): void
    {
        [$order, $lines, $maker, $checker] = $this->scenario();
        OrganizationSetting::query()->create([
            'organization_id' => $this->organization()->id, 'key' => 'purchasing.over_receipt_bps', 'value' => '500',
        ]);
        $this->actingAs($maker)->postJson(self::GRN, $this->grnPayload($order, [[$lines['GRN-A'], '105']]))->assertCreated();
        $this->actingAs($maker)->postJson(self::GRN, $this->grnPayload($order, [[$lines['GRN-A'], '106']]))->assertStatus(422);
    }

    #[Test]
    public function a_receipt_posts_once_only_and_pending_inspection_blocks_posting(): void
    {
        [$order, $lines, $maker, $checker, $warehouse, $p] = $this->scenario();

        $pending = $this->approvedGrn($this->grnPayload($order, [[$lines['GRN-A'], '5', '0', '0', '5']]), $maker, $checker);
        $this->actingAs($checker)->postJson(self::GRN."/{$pending}/post")->assertStatus(422)->assertJsonPath('code', 'INSPECTION_PENDING');
        $this->assertSame(0, StockPosting::query()->count());

        $id = $this->receive($order, [[$lines['GRN-A'], '10']], $maker, $checker);
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/post")->assertStatus(409)->assertJsonPath('code', 'GRN_ALREADY_POSTED');
        $this->assertSame('10.0000', $this->onHand($p['A'], $warehouse));
        $this->assertSame(1, StockPosting::query()->count());
        $this->assertTrue(AuditLog::query()->where('event', 'goods_receipt.posted')->exists());
    }

    #[Test]
    public function approval_is_maker_checker_and_only_approved_receipts_post(): void
    {
        [$order, $lines, $maker, $checker] = $this->scenario();
        $id = $this->actingAs($maker)->postJson(self::GRN, $this->grnPayload($order, [[$lines['GRN-A'], '5']]))->json('data.id');
        $this->actingAs($maker)->postJson(self::GRN."/{$id}/post")->assertStatus(422);
        $this->actingAs($maker)->postJson(self::GRN."/{$id}/submit")->assertOk();
        $this->actingAs($maker)->postJson(self::GRN."/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/approve")->assertOk();

        $poster = $this->userWithPermissions([P::GRN_VIEW]);
        $this->actingAs($poster)->postJson(self::GRN."/{$id}/post")->assertForbidden();
    }

    #[Test]
    public function weighted_average_cost_uses_the_net_order_price(): void
    {
        [$order, $lines, $maker, $checker, $warehouse, $p] = $this->scenario();
        $this->stockIn($warehouse, $p['A'], '10', '5.00');
        $this->receive($order, [[$lines['GRN-A'], '10']], $maker, $checker);

        // 10 @ 5 + 10 @ 10 = 150 / 20 = 7.50
        $pool = ProductCostPool::query()->where('product_id', $p['A']->id)->sole();
        $this->assertSame('20.0000', $pool->quantity);
        $this->assertSame('150.0000', $pool->total_value);
    }

    #[Test]
    public function foreign_currency_orders_cannot_be_posted_without_exchange_rates(): void
    {
        [$order, $lines, $maker, $checker] = $this->scenario('USD');
        $id = $this->approvedGrn($this->grnPayload($order, [[$lines['GRN-A'], '5']]), $maker, $checker);
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/post")->assertStatus(422)->assertJsonPath('code', 'FX_NOT_SUPPORTED');
        $this->assertSame(0, StockPosting::query()->count());
    }

    #[Test]
    public function a_posted_receipt_can_be_reversed_with_a_reason_and_the_order_is_restored(): void
    {
        [$order, $lines, $maker, $checker, $warehouse, $p] = $this->scenario();
        $id = $this->receive($order, [[$lines['GRN-A'], '100'], [$lines['GRN-B'], '50']], $maker, $checker);
        $this->actingAs($maker)->getJson(self::PO."/{$order}")->assertJsonPath('data.status', 'fully_received');

        $this->actingAs($checker)->postJson(self::GRN."/{$id}/reverse", [])->assertStatus(422);
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/reverse", ['reason' => 'Wrong delivery'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('0.0000', $this->onHand($p['A'], $warehouse));
        $this->actingAs($maker)->getJson(self::PO."/{$order}")->assertJsonPath('data.status', 'approved')->assertJsonPath('data.lines.0.quantity_received', '0.0000');
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/reverse", ['reason' => 'again'])->assertStatus(409);
    }

    #[Test]
    public function cancelling_a_partly_received_order_keeps_what_was_received(): void
    {
        [$order, $lines, $maker, $checker, $warehouse, $p] = $this->scenario();
        $this->receive($order, [[$lines['GRN-A'], '30']], $maker, $checker);
        $draft = $this->actingAs($maker)->postJson(self::GRN, $this->grnPayload($order, [[$lines['GRN-A'], '10']]))->json('data.id');

        $this->actingAs($maker)->postJson(self::PO."/{$order}/cancel", ['reason' => 'Supplier cannot deliver the rest'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('30.0000', $this->onHand($p['A'], $warehouse));
        $this->actingAs($maker)->getJson(self::PO."/{$order}")->assertJsonPath('data.lines.0.quantity_received', '30.0000');

        // The open draft can no longer be submitted.
        $this->actingAs($maker)->postJson(self::GRN."/{$draft}/submit")->assertStatus(409);
        $this->assertSame('cancelled', PurchaseOrder::query()->firstOrFail()->status->value);
    }

    #[Test]
    public function stock_impact_and_scoping(): void
    {
        [$order, $lines, $maker, $checker, $warehouse] = $this->scenario();
        $id = $this->approvedGrn($this->grnPayload($order, [[$lines['GRN-A'], '7', '1']]), $maker, $checker);
        $this->actingAs($maker)->getJson(self::GRN."/{$id}/stock-impact")->assertOk()
            ->assertJsonPath('data.lines.0.quantity_to_add', '7.0000')->assertJsonPath('data.lines.0.on_hand_after', '7.0000')->assertJsonPath('data.lines.0.quantity_not_stocked', '1.0000');

        $other = $this->userWithPermissions($this->allPurchasing(), ['organization_id' => $this->otherOrganization()->id]);
        $this->actingAs($other)->getJson(self::GRN."/{$id}")->assertNotFound();
        $this->actingAs($this->userWithPermissions([P::GRN_VIEW]))->getJson(self::GRN."/{$id}")->assertOk()->assertJsonPath('data.lines.0.unit_cost', null);
    }
}
