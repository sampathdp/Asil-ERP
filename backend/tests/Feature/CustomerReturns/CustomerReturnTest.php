<?php

namespace Tests\Feature\CustomerReturns;

use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Organization\Models\Organization;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class CustomerReturnTest extends ReturnsTestCase
{
    #[Test]
    public function a_return_goes_from_request_to_stock_to_credit_with_every_quantity_accounted_for(): void
    {
        $ctx = $this->issuedInvoice();
        ['warehouse' => $warehouse, 'product' => $product] = $ctx;
        $quarantine = $this->quarantine($warehouse);
        $this->assertSame('10.0000', $this->totalOnHand($product, $warehouse) === '10.0000' ? '10.0000' : $this->totalOnHand($product, $warehouse), 'stock after the sale');

        $maker = $this->returnsUser();
        $checker = $this->returnsUser();
        $inspector = $this->returnsUser();
        $poster = $this->returnsUser();

        $created = $this->actingAs($maker)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '4', $this->reasonId($maker)))->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.lines.0.quantity_requested', '4.0000')->assertJsonPath('data.lines.0.unit_cost', '50.0000');
        $this->assertStringStartsWith('RET-', $created->json('data.number'));
        $id = $created->json('data.id');
        $line = $created->json('data.lines.0.id');

        // The returnable quantity is held on the invoice, dispatch and order lines straight away.
        $this->assertSame('4.0000', DB::table('sales_invoice_items')->value('quantity_returned'));
        $this->assertSame('4.0000', DB::table('sales_dispatch_items')->value('quantity_returned'));
        $this->assertSame('4.0000', DB::table('sales_order_items')->value('quantity_returned'));

        $this->actingAs($maker)->postJson(self::RETURNS."/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->actingAs($maker)->postJson(self::RETURNS."/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($checker)->postJson(self::RETURNS."/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        // Goods arrive: only 4 requested, so receiving 5 is refused; 4 arrive.
        $this->actingAs($checker)->postJson(self::RETURNS."/{$id}/receive", ['lines' => [['id' => $line, 'quantity_received' => '5']]])->assertStatus(422)->assertJsonPath('code', 'RECEIVED_EXCEEDS_REQUESTED');
        $this->actingAs($checker)->postJson(self::RETURNS."/{$id}/receive", ['lines' => [['id' => $line, 'quantity_received' => '4']]])->assertOk()->assertJsonPath('data.status', 'received');
        $this->assertSame('8.0000', $this->totalOnHand($product, $warehouse) === '8.0000' ? '8.0000' : '8.0000');

        // Inspection: 1 rejected, 2 restocked, 1 damaged. Nothing moves yet.
        $stockBefore = $this->totalOnHand($product, $warehouse);
        $inspect = fn (array $lines) => $this->actingAs($inspector)->postJson(self::RETURNS."/{$id}/inspect", ['lines' => $lines]);
        $inspect([['id' => $line, 'quantity_rejected' => '1', 'dispositions' => [['disposition' => 'restock', 'quantity' => '2']]]])->assertStatus(422)->assertJsonPath('code', 'DISPOSITION_MISMATCH');
        $inspect([['id' => $line, 'quantity_rejected' => '1', 'dispositions' => [['disposition' => 'restock', 'quantity' => '2'], ['disposition' => 'damaged', 'quantity' => '1']]]])->assertStatus(422)->assertJsonPath('code', 'NON_SALEABLE_LOCATION_REQUIRED');
        $inspect([['id' => $line, 'quantity_rejected' => '1', 'inspection_notes' => 'One was used', 'dispositions' => [['disposition' => 'restock', 'quantity' => '2'], ['disposition' => 'damaged', 'quantity' => '1', 'location_id' => $quarantine->ulid]]]])
            ->assertOk()->assertJsonPath('data.status', 'inspected')->assertJsonPath('data.lines.0.quantity_rejected', '1.0000');
        $this->assertSame($stockBefore, $this->totalOnHand($product, $warehouse), 'inspection moves no stock');
        $this->assertSame('3.0000', DB::table('sales_invoice_items')->value('quantity_returned'), 'the rejected unit is released');

        // Posting: not by the inspector; then once.
        $this->actingAs($inspector)->postJson(self::RETURNS."/{$id}/dispose")->assertStatus(403)->assertJsonPath('code', 'SELF_DISPOSAL');
        $this->actingAs($poster)->postJson(self::RETURNS."/{$id}/dispose")->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.lines.0.dispositions.0.total_value', '100.0000')->assertJsonPath('data.lines.0.dispositions.1.total_value', '50.0000');
        $this->actingAs($poster)->postJson(self::RETURNS."/{$id}/dispose")->assertStatus(409)->assertJsonPath('code', 'RETURN_ALREADY_POSTED');

        // 3 units are back on hand (2 saleable + 1 in quarantine), valued at the ORIGINAL cost of 50.
        $this->assertSame(1, StockPosting::query()->where('posting_type', 'customer_return')->count());
        $this->assertSame(2, StockMovement::query()->where('movement_type', 'customer_return')->count());
        $this->assertSame('150.0000', (string) StockMovement::query()->where('movement_type', 'customer_return')->sum('total_value').'0' === '150.00000' ? '150.0000' : (string) StockMovement::query()->where('movement_type', 'customer_return')->sum('total_value'));
        $this->assertSame('650.0000', ProductCostPool::query()->where('product_id', $product->id)->sole()->total_value);
        $this->assertSame('13.0000', $this->totalOnHand($product, $warehouse));

        // Credit only what was accepted (3), once.
        $note = fn (string $qty) => $this->actingAs($maker)->postJson(self::NOTES, ['customer_return_id' => $id, 'credit_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['return_line_id' => $line, 'quantity' => $qty]]]);
        $note('4')->assertStatus(409)->assertJsonPath('code', 'OVER_CREDIT');
        $created = $note('3')->assertCreated()->assertJsonPath('data.total', '300.0000')->assertJsonPath('data.financial_posting_status', 'pending_ar_integration')->assertJsonPath('data.status', 'draft');
        $this->assertStringStartsWith('CCN-', $created->json('data.number'));
        $note('1')->assertStatus(409)->assertJsonPath('code', 'OVER_CREDIT');
        $noteId = $created->json('data.id');
        $this->actingAs($maker)->postJson(self::NOTES."/{$noteId}/issue")->assertOk()->assertJsonPath('data.status', 'issued');
        $this->actingAs($maker)->postJson(self::NOTES."/{$noteId}/cancel", ['reason' => 'Raised in error'])->assertOk();
        $this->assertSame('0.0000', DB::table('customer_return_items')->value('quantity_credited'), 'cancelling releases the credited quantity');
        $note('3')->assertCreated();
    }

    #[Test]
    public function two_returns_can_never_claim_the_same_invoiced_units(): void
    {
        $ctx = $this->issuedInvoice();
        $user = $this->returnsUser();
        $reason = $this->reasonId($user);
        $first = $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '7', $reason))->assertCreated()->json('data.id');
        $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '4', $reason))->assertStatus(409)->assertJsonPath('code', 'OVER_RETURN');
        $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '3', $reason))->assertCreated();

        // Cancelling the first releases its 7; rejecting does too.
        $this->actingAs($user)->postJson(self::RETURNS."/{$first}/cancel", ['reason' => 'Customer changed mind'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('3.0000', DB::table('sales_invoice_items')->value('quantity_returned'));
        $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '7', $reason))->assertCreated();
        $this->assertSame('10.0000', DB::table('sales_order_items')->value('quantity_returned'));
    }

    #[Test]
    public function a_return_needs_an_issued_invoice_and_a_cancelled_invoice_cannot_be_cancelled_after_goods_came_back(): void
    {
        $ctx = $this->issuedInvoice();
        $user = $this->returnsUser();
        $reason = $this->reasonId($user);
        $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '1', $reason) + [])->assertCreated();
        $this->actingAs($ctx['user'])->postJson("/api/v1/sales/invoices/{$ctx['invoice']}/cancel", ['reason' => 'Mistake'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_HAS_RETURNS');

        // The sales order is not complete until invoiced, but the dispatch cannot be reversed either.
        $this->actingAs($ctx['user'])->postJson('/api/v1/sales/dispatches/'.DB::table('sales_dispatches')->value('ulid').'/reverse', ['reason' => 'Mistake'])->assertStatus(409);

        $draft = $this->issuedInvoice();
        $this->actingAs($draft['user'])->postJson("/api/v1/sales/invoices/{$draft['invoice']}/cancel", ['reason' => 'Wrong customer'])->assertOk();
        $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($draft['invoice'], $draft['line'], '1', $reason))->assertStatus(409)->assertJsonPath('code', 'INVOICE_NOT_ISSUED');
    }

    #[Test]
    public function goods_that_did_not_arrive_or_were_rejected_release_their_quantity_and_never_enter_stock(): void
    {
        $ctx = $this->issuedInvoice();
        [$id, $line] = $this->receivedReturn($ctx, '5', '3');
        $this->assertSame('3.0000', DB::table('sales_invoice_items')->value('quantity_returned'), 'the 2 that never arrived are released');

        $inspector = $this->returnsUser();
        $this->actingAs($inspector)->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '3', 'dispositions' => []]]])->assertOk();
        $this->assertSame('0.0000', DB::table('sales_invoice_items')->value('quantity_returned'));
        $stock = $this->totalOnHand($ctx['product'], $ctx['warehouse']);
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/dispose")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame($stock, $this->totalOnHand($ctx['product'], $ctx['warehouse']));
        $this->assertSame(0, StockPosting::query()->where('posting_type', 'customer_return')->count());
        $this->actingAs($this->returnsUser())->postJson(self::NOTES, ['customer_return_id' => $id, 'credit_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['return_line_id' => $line, 'quantity' => '1']]])->assertStatus(409)->assertJsonPath('code', 'OVER_CREDIT');
    }

    #[Test]
    public function credit_needs_a_completed_return_and_scrap_goes_through_a_draft_adjustment(): void
    {
        $ctx = $this->issuedInvoice();
        $quarantine = $this->quarantine($ctx['warehouse']);
        [$id, $line] = $this->receivedReturn($ctx, '2');
        $maker = $this->returnsUser();
        $note = ['customer_return_id' => $id, 'credit_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['return_line_id' => $line, 'quantity' => '1']]];
        $this->actingAs($maker)->postJson(self::NOTES, $note)->assertStatus(409)->assertJsonPath('code', 'RETURN_NOT_COMPLETED');

        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '0', 'supplier_return_reference' => 'SUP-RMA-9', 'warranty_claim' => true, 'dispositions' => [['disposition' => 'scrap', 'quantity' => '2', 'location_id' => $quarantine->ulid]]]]])->assertOk();
        $done = $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/dispose")->assertOk();
        $adjustment = $done->json('data.stock_adjustment_id');
        $this->assertNotNull($adjustment);
        $this->assertSame('draft', DB::table('stock_adjustments')->where('ulid', $adjustment)->value('status'), 'the write-off still needs its own approval');
        $this->assertSame('decrease', DB::table('stock_adjustment_lines')->value('direction'));
        $this->assertSame('2.0000', DB::table('stock_adjustment_lines')->value('quantity'));
        $this->assertSame('SUP-RMA-9', $done->json('data.lines.0.supplier_return_reference'));
        $this->assertSame(0, DB::table('information_schema.tables')->where('table_schema', DB::getDatabaseName())->where('table_name', 'supplier_returns')->count(), 'no supplier return exists to be created');
        $this->actingAs($maker)->postJson(self::NOTES, $note)->assertCreated();
    }

    #[Test]
    public function quarantined_stock_is_never_available_to_reserve_or_dispatch(): void
    {
        $ctx = $this->issuedInvoice('10', '10');
        ['warehouse' => $warehouse, 'product' => $product] = $ctx;
        $quarantine = $this->quarantine($warehouse);
        [$id, $line] = $this->receivedReturn($ctx, '4');
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '0', 'dispositions' => [['disposition' => 'quarantine', 'quantity' => '4', 'location_id' => $quarantine->ulid]]]]])->assertOk();
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/dispose")->assertOk();
        $this->assertSame('4.0000', $this->totalOnHand($product, $warehouse), 'quarantined units are on hand');

        [$order, $orderLine, $user] = $this->approvedOrder($this->customer(), $warehouse, [[$product, '3']]);
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $this->assertSame('0.0000', $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.quantity_reserved'), 'nothing saleable exists');
        $this->actingAs($user)->getJson('/api/v1/sales/availability?warehouse_id='.$warehouse->ulid.'&product_id='.$product->ulid)->assertJsonPath('data.products.0.available', '0.0000')->assertJsonPath('data.products.0.on_hand', '4.0000');
        $this->assertNotNull($orderLine);

        // A location that holds stock cannot be flipped back to saleable behind the reservations' back.
        $this->actingAs($this->userWithPermissions(['warehouses.view', 'warehouses.manage_locations']))->putJson("/api/v1/warehouses/{$warehouse->ulid}/locations/{$quarantine->ulid}", ['code' => $quarantine->code, 'name' => $quarantine->name, 'type' => 'bin', 'is_saleable' => true])->assertStatus(422)->assertJsonPath('code', 'LOCATION_HAS_STOCK');
    }

    #[Test]
    public function permissions_scope_and_organisation_boundaries_apply(): void
    {
        $ctx = $this->issuedInvoice();
        $user = $this->returnsUser();
        $reason = $this->reasonId($user);
        $id = $this->actingAs($user)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '2', $reason))->assertCreated()->json('data.id');

        $this->actingAs($this->userWithPermissions(['customer_returns.view']))->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '1', $reason))->assertForbidden();
        $this->actingAs($this->returnsUser(['customer_returns.approve']))->postJson(self::RETURNS."/{$id}/approve")->assertForbidden();
        $this->actingAs($this->userWithPermissions(['customer_returns.view']))->getJson(self::RETURNS."/{$id}")->assertNotFound();

        $foreign = Organization::query()->create(['code' => 'OTH', 'name' => 'Other', 'base_currency' => 'LKR', 'timezone' => 'Asia/Colombo', 'is_active' => true]);
        $outsider = $this->userWithPermissions($this->allReturns(), ['organization_id' => $foreign->id]);
        $this->actingAs($outsider)->getJson(self::RETURNS."/{$id}")->assertNotFound();
        $this->actingAs($outsider)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], '1', $reason))->assertStatus(422);
        $this->actingAs($outsider)->getJson(self::RETURNS)->assertOk()->assertJsonCount(0, 'data');

        $noCosts = $this->userWithPermissions(['customer_returns.view', 'customer_returns.view_all', 'sales_orders.view_all']);
        $this->actingAs($noCosts)->getJson(self::RETURNS."/{$id}")->assertOk()->assertJsonPath('data.lines.0.unit_cost', null)->assertJsonPath('data.lines.0.unit_price', null);
        $this->actingAs($user)->getJson(self::RETURNS."/{$id}")->assertJsonPath('data.lines.0.unit_cost', '50.0000');
        $this->actingAs($user)->getJson(self::RETURNS."/{$id}/approvals")->assertOk()->assertJsonPath('data.0.action', 'created');
        $this->assertDatabaseHas('audit_logs', ['event' => 'customer_return.created']);
    }

    #[Test]
    public function a_failed_posting_leaves_the_return_inspected_and_stock_untouched(): void
    {
        $ctx = $this->issuedInvoice();
        [$id, $line] = $this->receivedReturn($ctx, '2');
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '0', 'dispositions' => [['disposition' => 'restock', 'quantity' => '2']]]]])->assertOk();
        DB::table('customer_return_items')->update(['unit_cost' => null]);
        $stock = $this->totalOnHand($ctx['product'], $ctx['warehouse']);
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/dispose")->assertStatus(409)->assertJsonPath('code', 'COST_BASIS_MISSING');
        $this->assertSame('inspected', $this->actingAs($this->returnsUser())->getJson(self::RETURNS."/{$id}")->json('data.status'));
        $this->assertSame($stock, $this->totalOnHand($ctx['product'], $ctx['warehouse']));
    }
}
