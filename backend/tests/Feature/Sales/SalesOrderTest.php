<?php

namespace Tests\Feature\Sales;

use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Organization\Models\Organization;
use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use PHPUnit\Framework\Attributes\Test;

class SalesOrderTest extends SalesTestCase
{
    #[Test]
    public function an_order_snapshots_the_price_for_its_channel_and_terms_and_totals_are_calculated_by_the_server(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-A', '100.00', '95.00', '120.00');
        $b = $this->pricedProduct('SO-B', '10.50', '10.00', '12.00');
        $customer = $this->customer();
        $user = $this->salesUser();

        $credit = $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($customer, $warehouse, [[$a, '3'], [$b, '4']]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.subtotal', '342.0000')
            ->assertJsonPath('data.total', '342.0000')
            ->assertJsonPath('data.lines.0.unit_price', '100.0000')
            ->assertJsonPath('data.lines.0.price_type', 'wholesale_credit')
            ->assertJsonPath('data.lines.1.line_total', '42.0000');
        $this->assertStringStartsWith('SO-', $credit->json('data.number'));

        $cash = $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($customer, $warehouse, [[$a, '1']], ['payment_terms' => 'cash']))
            ->assertCreated()->assertJsonPath('data.lines.0.unit_price', '95.0000');
        $retail = $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($customer, $warehouse, [[$a, '1']], ['sales_channel' => 'retail', 'payment_terms' => 'cash']))
            ->assertCreated()->assertJsonPath('data.lines.0.unit_price', '120.0000');

        // A later price change never touches existing orders.
        $this->setPrice($a, PriceType::WholesaleCredit, '999.00', \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString());
        $this->actingAs($user)->getJson(self::ORDERS.'/'.$credit->json('data.id'))->assertOk()->assertJsonPath('data.lines.0.unit_price', '100.0000');
        $this->assertNotSame($cash->json('data.id'), $retail->json('data.id'));
    }

    #[Test]
    public function retail_credit_missing_price_inactive_customer_and_fractional_pieces_are_refused(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-R');
        $unpriced = $this->makeProduct('SO-NOPRICE');
        $user = $this->salesUser();

        $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$a, '1']], ['sales_channel' => 'retail', 'payment_terms' => 'credit']))
            ->assertStatus(422)->assertJsonPath('code', 'RETAIL_CASH_ONLY');
        $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$unpriced, '1']]))
            ->assertStatus(422)->assertJsonPath('code', 'PRICE_NOT_SET');
        $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($this->customer(status: ApprovalStatus::Inactive), $warehouse, [[$a, '1']]))
            ->assertStatus(422);
        $this->actingAs($user)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$a, '1.5']]))
            ->assertStatus(422)->assertJsonPath('code', 'QUANTITY_INVALID');
        $this->assertDatabaseCount('sales_orders', 0);
    }

    #[Test]
    public function a_price_override_needs_its_permission_and_a_reason_and_is_recorded(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-O');
        $customer = $this->customer();
        $line = ['product_id' => $a->ulid, 'quantity' => '2', 'unit_price' => '80.00'];
        $payload = function () use (&$line, $customer, $warehouse) {
            return $this->orderPayload($customer, $warehouse, [], ['lines' => [$line]]);
        };

        $this->actingAs($this->salesUser([P::ORDERS_OVERRIDE_PRICE]))->postJson(self::ORDERS, $payload())
            ->assertStatus(403)->assertJsonPath('code', 'PRICE_OVERRIDE_FORBIDDEN');

        $boss = $this->salesUser();
        $this->actingAs($boss)->postJson(self::ORDERS, $payload())->assertStatus(422)->assertJsonPath('code', 'OVERRIDE_REASON_REQUIRED');

        $line['override_reason'] = 'Loyal customer';
        $this->actingAs($boss)->postJson(self::ORDERS, $payload())->assertCreated()
            ->assertJsonPath('data.lines.0.list_price', '100.0000')
            ->assertJsonPath('data.lines.0.unit_price', '80.0000')
            ->assertJsonPath('data.lines.0.price_overridden', true)
            ->assertJsonPath('data.total', '160.0000');
        $this->assertDatabaseHas('sales_order_items', ['override_reason' => 'Loyal customer', 'override_by' => $boss->id]);
    }

    #[Test]
    public function prices_are_hidden_without_the_view_prices_permission(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-H');
        $id = $this->actingAs($this->salesUser())->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$a, '2']]))->json('data.id');

        $this->actingAs($this->salesUser([P::ORDERS_VIEW_PRICES]))->getJson(self::ORDERS."/{$id}")->assertOk()
            ->assertJsonPath('data.total', null)->assertJsonPath('data.lines.0.unit_price', null)->assertJsonPath('data.lines.0.quantity_requested', '2.0000');
    }

    #[Test]
    public function representatives_only_serve_and_see_their_own_customers(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-S');
        $repUser = $this->salesUser([P::ORDERS_VIEW_ALL]);
        $mine = $this->customer($this->rep($repUser));
        $theirs = $this->customer($this->rep());

        $id = $this->actingAs($repUser)->postJson(self::ORDERS, $this->orderPayload($mine, $warehouse, [[$a, '1']]))->assertCreated()->json('data.id');
        $this->actingAs($repUser)->postJson(self::ORDERS, $this->orderPayload($theirs, $warehouse, [[$a, '1']]))->assertStatus(422);

        $otherId = $this->actingAs($this->salesUser())->postJson(self::ORDERS, $this->orderPayload($theirs, $warehouse, [[$a, '1']]))->json('data.id');
        $this->actingAs($repUser)->getJson(self::ORDERS."/{$otherId}")->assertNotFound();
        $this->actingAs($repUser)->getJson(self::ORDERS)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->actingAs($repUser)->getJson('/api/v1/sales/customers')->assertOk()->assertJsonCount(1, 'data.customers')->assertJsonPath('data.customers.0.id', $mine->ulid);

        // Reassigning the customer later keeps the order's representative snapshot.
        $snapshot = $this->getJson(self::ORDERS."/{$id}")->json('data.sales_representative.id');
        $mine->forceFill(['sales_representative_id' => $theirs->sales_representative_id])->save();
        $this->actingAs($this->salesUser())->getJson(self::ORDERS."/{$id}")->assertJsonPath('data.sales_representative.id', $snapshot);
    }

    #[Test]
    public function approval_follows_maker_checker_and_records_history(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-M');
        $maker = $this->salesUser();
        $id = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$a, '1']]))->json('data.id');

        $this->actingAs($maker)->postJson(self::ORDERS."/{$id}/approve")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($maker)->putJson(self::ORDERS."/{$id}", $this->orderPayload($this->customer(), $warehouse, [[$a, '5']]))->assertStatus(409);

        $checker = $this->salesUser();
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.lines.0.quantity_approved', '1.0000');
        $this->getJson(self::ORDERS."/{$id}/approvals")->assertOk()->assertJsonCount(3, 'data');
        $this->assertDatabaseHas('audit_logs', ['event' => 'sales_order.approved', 'auditable_ulid' => $id]);
    }

    #[Test]
    public function credit_is_checked_honestly_and_overrides_need_permission_and_reason(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-C', '100.00');
        $small = $this->customer(limit: '500.00');
        $none = $this->customer(limit: '0.00');
        $maker = $this->salesUser([P::ORDERS_OVERRIDE_CREDIT]);

        // Within the limit: receivables (Stage 2.8) are bound, so the balance is verified too.
        $ok = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($small, $warehouse, [[$a, '5']]))->json('data.id');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$ok}/submit")->assertOk()->assertJsonPath('data.credit_check', 'verified');

        $big = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($small, $warehouse, [[$a, '6']]))->json('data.id');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$big}/submit")->assertStatus(422)->assertJsonPath('code', 'CREDIT_LIMIT_EXCEEDED');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$big}/submit", ['credit_override_reason' => 'Boss said so'])->assertStatus(422);

        $manager = $this->salesUser();
        $this->actingAs($manager)->postJson(self::ORDERS."/{$big}/submit")->assertStatus(422);
        $this->actingAs($manager)->postJson(self::ORDERS."/{$big}/submit", ['credit_override_reason' => 'Approved by director'])->assertOk()
            ->assertJsonPath('data.credit_check', 'override')->assertJsonPath('data.credit_override_reason', 'Approved by director');
        $this->assertDatabaseHas('audit_logs', ['event' => 'sales_order.credit_overridden', 'auditable_ulid' => $big]);

        $noCredit = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($none, $warehouse, [[$a, '1']]))->json('data.id');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$noCredit}/submit")->assertStatus(422)->assertJsonPath('code', 'CREDIT_NOT_ALLOWED');

        // Cash orders need no credit.
        $cash = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($none, $warehouse, [[$a, '1']], ['payment_terms' => 'cash']))->json('data.id');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$cash}/submit")->assertOk()->assertJsonPath('data.credit_check', 'not_required');
    }

    #[Test]
    public function reservations_are_partial_never_exceed_available_stock_and_do_not_move_stock(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-RES');
        $this->stockIn($warehouse, $a, '10', '50.00');
        $c = $this->customer();

        [$first, , $checker] = $this->approvedOrder($c, $warehouse, [[$a, '7']]);
        [$second] = $this->approvedOrder($c, $warehouse, [[$a, '7']]);
        $movements = StockMovement::query()->count();

        $this->actingAs($checker)->postJson(self::ORDERS."/{$first}/reserve")->assertOk()
            ->assertJsonPath('data.status', 'reserved')->assertJsonPath('data.lines.0.quantity_reserved', '7.0000');
        // Only 3 left for the second order: partial.
        $this->actingAs($checker)->postJson(self::ORDERS."/{$second}/reserve")->assertOk()
            ->assertJsonPath('data.status', 'partially_reserved')->assertJsonPath('data.lines.0.quantity_reserved', '3.0000');

        $this->assertSame('10.0000', $this->onHand($a, $warehouse));
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame('0.0000', $this->getJson('/api/v1/sales/availability?warehouse_id='.$warehouse->ulid.'&search=SO-RES')->json('data.products.0.available'));
        $this->assertSame('10.0000', $this->getJson('/api/v1/sales/availability?warehouse_id='.$warehouse->ulid.'&search=SO-RES')->json('data.products.0.on_hand'));

        // Repeating a reserve changes nothing.
        $this->actingAs($checker)->postJson(self::ORDERS."/{$second}/reserve")->assertOk()->assertJsonPath('data.lines.0.quantity_reserved', '3.0000');

        // Releasing the first frees stock for the second.
        $this->actingAs($checker)->postJson(self::ORDERS."/{$first}/release", ['reason' => 'Customer called'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($checker)->postJson(self::ORDERS."/{$second}/reserve")->assertOk()->assertJsonPath('data.status', 'reserved')->assertJsonPath('data.lines.0.quantity_reserved', '7.0000');
        $this->assertSame(4, \DB::table('stock_reservation_events')->count());
    }

    #[Test]
    public function reserving_needs_its_permission_an_approved_order_and_cancelling_releases_everything(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-CAN');
        $this->stockIn($warehouse, $a, '5', '50.00');
        $maker = $this->salesUser();
        $id = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$a, '5']]))->json('data.id');

        $this->actingAs($maker)->postJson(self::ORDERS."/{$id}/reserve")->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_RESERVABLE');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$id}/submit")->assertOk();
        $checker = $this->salesUser();
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/approve")->assertOk();
        $this->actingAs($this->salesUser([P::RESERVATIONS_RESERVE]))->postJson(self::ORDERS."/{$id}/reserve")->assertForbidden();

        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/reserve")->assertOk()->assertJsonPath('data.status', 'reserved');
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/cancel", ['reason' => 'Customer cancelled'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('5.0000', $this->actingAs($checker)->getJson('/api/v1/sales/availability?warehouse_id='.$warehouse->ulid.'&search=SO-CAN')->json('data.products.0.available'));
        $this->assertSame('closed', StockReservation::query()->sole()->status);
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/approve")->assertStatus(422);
    }

    #[Test]
    public function an_approved_order_is_revised_with_history_and_reservations_follow_the_new_quantity(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-REV', '100.00');
        $b = $this->pricedProduct('SO-REV2', '10.00');
        $this->stockIn($warehouse, $a, '20', '50.00');
        [$id, , $checker] = $this->approvedOrder($this->customer(), $warehouse, [[$a, '10']]);
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/reserve")->assertOk();
        $line = $this->getJson(self::ORDERS."/{$id}")->json('data.lines.0.id');

        $this->actingAs($this->salesUser([P::ORDERS_REVISE]))->postJson(self::ORDERS."/{$id}/revise", ['reason' => 'Less', 'lines' => [['id' => $line, 'quantity' => '4']]])->assertForbidden();

        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/revise", [
            'reason' => 'Customer wants fewer, plus new part',
            'lines' => [['id' => $line, 'quantity' => '4'], ['product_id' => $b->ulid, 'quantity' => '3']],
        ])->assertOk()
            ->assertJsonPath('data.revision_no', 1)
            ->assertJsonPath('data.lines.0.quantity_approved', '4.0000')
            ->assertJsonPath('data.lines.0.quantity_reserved', '4.0000')
            ->assertJsonPath('data.lines.1.quantity_approved', '3.0000')
            ->assertJsonPath('data.total', '430.0000');

        $this->assertSame('16.0000', $this->getJson('/api/v1/sales/availability?warehouse_id='.$warehouse->ulid.'&search=SO-REV')->json('data.products.0.available'));
        $this->getJson(self::ORDERS."/{$id}/revisions")->assertOk()->assertJsonCount(1, 'data.revisions');
        $this->assertDatabaseHas('sales_order_revisions', ['revision_no' => 1, 'reason' => 'Customer wants fewer, plus new part']);

        // Dispatched quantity can never be silently reduced.
        \DB::table('sales_order_items')->where('ulid', $line)->update(['quantity_dispatched' => '3.0000']);
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/revise", ['reason' => 'Too low', 'lines' => [['id' => $line, 'quantity' => '2']]])
            ->assertStatus(409)->assertJsonPath('code', 'BELOW_DISPATCHED');
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/cancel", ['reason' => 'Changed mind'])->assertStatus(409)->assertJsonPath('code', 'ORDER_HAS_DISPATCHES');
    }

    #[Test]
    public function other_organisations_cannot_see_orders_and_stock_balances_are_untouched(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('SO-ORG');
        $this->stockIn($warehouse, $a, '5', '10.00');
        [$id, , $checker] = $this->approvedOrder($this->customer(), $warehouse, [[$a, '5']]);
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/reserve")->assertOk();

        $foreign = Organization::query()->create(['code' => 'OTH', 'name' => 'Other', 'base_currency' => 'LKR', 'timezone' => 'Asia/Colombo', 'is_active' => true]);
        $outsider = $this->userWithPermissions($this->allSales(), ['organization_id' => $foreign->id]);
        $this->actingAs($outsider)->getJson(self::ORDERS."/{$id}")->assertNotFound();
        $this->actingAs($outsider)->postJson(self::ORDERS."/{$id}/cancel", ['reason' => 'nope'])->assertNotFound();
        $this->assertSame('5.0000', (string) StockBalance::query()->where('product_id', $a->id)->value('quantity_on_hand'));
    }
}
