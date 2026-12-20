<?php

namespace Tests\Feature\Sales;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\InventoryPermissions;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;

class SalesFulfilmentTest extends SalesTestCase
{
    private const PICKS = '/api/v1/sales/picks';

    private const DISPATCHES = '/api/v1/sales/dispatches';

    private const INVOICES = '/api/v1/sales/invoices';

    /** @return array{0: string, 1: string, 2: User, 3: Warehouse, 4: Product, 5: string} order id, order line id, user, warehouse, product, customer id */
    private function reservedOrder(string $stock = '10', string $qty = '6'): array
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('FUL-A', '100.00');
        $this->stockIn($warehouse, $product, $stock, '50.00');
        $customer = $this->customer();
        [$order, , $user] = $this->approvedOrder($customer, $warehouse, [[$product, $qty]]);
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $line = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');

        return [$order, $line, $this->userWithPermissions(array_merge($this->allSales(), [InventoryPermissions::VIEW_COSTS])), $warehouse, $product, $customer->ulid];
    }

    private function draftDispatch(User $user, string $order, string $line, string $qty, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->postJson(self::DISPATCHES, array_merge([
            'sales_order_id' => $order,
            'dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'transport_method' => 'Company truck',
            'vehicle_number' => 'WP-1234',
            'driver_name' => 'Kamal',
            'delivery_reference' => 'DR-1',
            'lines' => [['order_line_id' => $line, 'quantity' => $qty]],
        ], $extra));
    }

    #[Test]
    public function picking_lists_show_reserved_quantities_and_record_partial_picks_and_shortages(): void
    {
        [$order, $line, $user, $warehouse, $product] = $this->reservedOrder();
        $location = $this->makeLocation($warehouse, 'A-01');

        $pick = $this->actingAs($user)->postJson(self::PICKS, ['sales_order_id' => $order])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.lines.0.quantity_to_pick', '6.0000')
            ->assertJsonPath('data.lines.0.quantity_reserved', '6.0000')
            ->assertJsonPath('data.lines.0.order_line_id', $line);
        $this->assertStringStartsWith('PCK-', $pick->json('data.number'));
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'picking');
        // Everything reserved is already on the open list.
        $this->actingAs($user)->postJson(self::PICKS, ['sales_order_id' => $order])->assertStatus(409)->assertJsonPath('code', 'NOTHING_TO_PICK');

        $id = $pick->json('data.id');
        $lineId = $pick->json('data.lines.0.id');
        $this->actingAs($user)->postJson(self::PICKS."/{$id}/confirm", ['lines' => [['id' => $lineId, 'quantity_picked' => '7']]])->assertStatus(422)->assertJsonPath('code', 'PICKED_EXCEEDS_REQUIRED');
        $this->actingAs($user)->postJson(self::PICKS."/{$id}/confirm", ['lines' => [['id' => $lineId, 'quantity_picked' => '4', 'notes' => 'Two were damaged']]])->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.lines.0.quantity_picked', '4.0000')
            ->assertJsonPath('data.lines.0.quantity_short', '2.0000');
        // No open list left: the order is no longer "picking", and picking moved no stock.
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'reserved');
        $this->assertSame('10.0000', $this->onHand($product, $warehouse));
        $this->assertSame(1, StockPosting::query()->count());
        unset($location);
    }

    #[Test]
    public function a_dispatch_moves_stock_once_through_the_ledger_and_records_the_cost_basis(): void
    {
        [$order, $line, $user, $warehouse, $product] = $this->reservedOrder();

        $d = $this->draftDispatch($user, $order, $line, '4')->assertCreated()->assertJsonPath('data.status', 'draft');
        $this->assertStringStartsWith('DSP-', $d->json('data.number'));
        $id = $d->json('data.id');
        $this->assertSame('10.0000', $this->onHand($product, $warehouse), 'a draft dispatch moves nothing');

        $this->actingAs($user)->postJson(self::DISPATCHES."/{$id}/post")->assertOk()
            ->assertJsonPath('data.status', 'posted')
            ->assertJsonPath('data.lines.0.unit_cost', '50.0000')
            ->assertJsonPath('data.lines.0.total_cost', '200.0000');

        $this->assertSame('6.0000', $this->onHand($product, $warehouse));
        $posting = StockPosting::query()->where('posting_type', 'sales_dispatch')->sole();
        $this->assertSame('sales_dispatch', $posting->source_type);
        $movement = StockMovement::query()->where('stock_posting_id', $posting->id)->sole();
        $this->assertSame('sales_dispatch', $movement->movement_type->value);
        $this->assertSame('4.0000', $movement->quantity_out);
        $this->assertSame('300.0000', ProductCostPool::query()->where('product_id', $product->id)->sole()->total_value);
        $this->assertDatabaseHas('sales_dispatch_items', ['sales_order_item_id' => \DB::table('sales_order_items')->value('id'), 'stock_movement_id' => $movement->id, 'unit_cost' => '50.0000']);

        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'partially_dispatched')
            ->assertJsonPath('data.lines.0.quantity_dispatched', '4.0000')->assertJsonPath('data.lines.0.quantity_reserved', '2.0000');
        $this->assertSame('2.0000', StockReservation::query()->sole()->outstanding()->toScale(4)->__toString());

        // Posting again is refused and nothing moves twice.
        $this->actingAs($user)->postJson(self::DISPATCHES."/{$id}/post")->assertStatus(409)->assertJsonPath('code', 'DISPATCH_ALREADY_POSTED');
        $this->assertSame('6.0000', $this->onHand($product, $warehouse));
        $this->assertSame(1, StockMovement::query()->where('movement_type', 'sales_dispatch')->count());

        // A posted dispatch is immutable.
        $this->actingAs($user)->putJson(self::DISPATCHES."/{$id}", ['dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['order_line_id' => $line, 'quantity' => '1']]])
            ->assertStatus(409)->assertJsonPath('code', 'DISPATCH_LOCKED');

        // The remaining reserved 2 can be dispatched; nothing more.
        $this->draftDispatch($user, $order, $line, '3')->assertStatus(409)->assertJsonPath('code', 'EXCEEDS_RESERVED');
        $second = $this->draftDispatch($user, $order, $line, '2')->assertCreated()->json('data.id');
        $this->actingAs($user)->postJson(self::DISPATCHES."/{$second}/post")->assertOk();
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'dispatched');
        $this->assertSame('4.0000', $this->onHand($product, $warehouse));
        $this->assertSame('closed', StockReservation::query()->sole()->status);
    }

    #[Test]
    public function dispatching_needs_reserved_approved_stock_the_right_warehouse_and_permissions(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('FUL-B');
        $this->stockIn($warehouse, $product, '5', '10.00');
        $maker = $this->salesUser();
        $draftOrder = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $warehouse, [[$product, '2']]))->json('data.id');
        $line = $this->getJson(self::ORDERS."/{$draftOrder}")->json('data.lines.0.id');

        $this->draftDispatch($maker, $draftOrder, $line, '1')->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_DISPATCHABLE');

        [$order, , $user] = $this->approvedOrder($this->customer(), $warehouse, [[$product, '2']]);
        $oline = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');
        $this->draftDispatch($user, $order, $oline, '1')->assertStatus(409)->assertJsonPath('code', 'EXCEEDS_RESERVED');

        $other = $this->makeWarehouse('OTHER');
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $foreignBin = $this->makeLocation($other, 'X-1');
        $this->draftDispatch($user, $order, $oline, '1', ['lines' => [['order_line_id' => $oline, 'quantity' => '1', 'warehouse_location_id' => $foreignBin->ulid]]])
            ->assertStatus(422)->assertJsonPath('code', 'WRONG_WAREHOUSE');

        $this->actingAs($this->userWithPermissions([P::DISPATCHES_VIEW]))->postJson(self::DISPATCHES, [])->assertForbidden();
        $id = $this->draftDispatch($user, $order, $oline, '1')->assertCreated()->json('data.id');
        $this->actingAs($this->userWithPermissions([P::DISPATCHES_VIEW, P::DISPATCHES_CREATE, P::ORDERS_VIEW_ALL]))->postJson(self::DISPATCHES."/{$id}/post")->assertForbidden();
        $this->actingAs($this->userWithPermissions([P::DISPATCHES_VIEW, P::ORDERS_VIEW_ALL]))->getJson(self::DISPATCHES."/{$id}")->assertOk()->assertJsonPath('data.lines.0.unit_cost', null);
    }

    #[Test]
    public function invoices_bill_only_dispatched_quantities_and_cannot_over_invoice(): void
    {
        [$order, $line, $user, , , $customerId] = $this->reservedOrder();
        $d = $this->draftDispatch($user, $order, $line, '4')->json('data.id');

        // Nothing is dispatched yet.
        $dispatchLine = $this->getJson(self::DISPATCHES."/{$d}")->json('data.lines.0.id');
        $this->actingAs($user)->postJson(self::INVOICES, ['sales_order_id' => $order, 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $dispatchLine, 'quantity' => '1']]])
            ->assertStatus(409)->assertJsonPath('code', 'DISPATCH_NOT_POSTED');
        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/post")->assertOk();

        $invoice = fn (string $qty) => $this->actingAs($user)->postJson(self::INVOICES, ['sales_order_id' => $order, 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $dispatchLine, 'quantity' => $qty]]]);

        $first = $invoice('3')->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.subtotal', '300.0000')->assertJsonPath('data.total', '300.0000')
            ->assertJsonPath('data.financial_posting_status', 'pending_ar_integration')
            ->assertJsonPath('data.lines.0.unit_price', '100.0000')
            ->assertJsonPath('data.lines.0.dispatch_number', $this->getJson(self::DISPATCHES."/{$d}")->json('data.number'));
        $this->assertStringStartsWith('INV-', $first->json('data.number'));
        $this->assertSame($first->json('data.due_date'), \Illuminate\Support\Carbon::now('Asia/Colombo')->addDays(30)->toDateString(), 'credit terms use the customer credit period');
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'partially_invoiced')->assertJsonPath('data.lines.0.quantity_invoiced', '3.0000');

        $invoice('2')->assertStatus(409)->assertJsonPath('code', 'OVER_INVOICE');
        $second = $invoice('1')->assertCreated();
        $invoice('1')->assertStatus(409)->assertJsonPath('code', 'OVER_INVOICE');

        // Cancelling releases the quantity for a new invoice.
        $this->actingAs($user)->postJson(self::INVOICES.'/'.$first->json('data.id').'/cancel', ['reason' => 'Wrong customer reference'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.lines.0.quantity_invoiced', '1.0000');
        $invoice('3')->assertCreated();
        $this->actingAs($user)->postJson(self::INVOICES.'/'.$second->json('data.id').'/issue')->assertOk()->assertJsonPath('data.status', 'issued');
        $this->actingAs($user)->postJson(self::INVOICES.'/'.$second->json('data.id').'/issue')->assertStatus(422);
        $this->assertNotNull($customerId);
    }

    #[Test]
    public function an_invoiced_dispatch_cannot_be_reversed_and_a_reversal_restores_stock_at_its_original_value(): void
    {
        [$order, $line, $user, $warehouse, $product] = $this->reservedOrder();
        $d = $this->draftDispatch($user, $order, $line, '4')->json('data.id');
        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/post")->assertOk();
        $dispatchLine = $this->getJson(self::DISPATCHES."/{$d}")->json('data.lines.0.id');
        $inv = $this->actingAs($user)->postJson(self::INVOICES, ['sales_order_id' => $order, 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $dispatchLine, 'quantity' => '4']]])->assertCreated()->json('data.id');

        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/reverse", ['reason' => 'Wrong goods'])->assertStatus(409)->assertJsonPath('code', 'DISPATCH_INVOICED');
        $this->actingAs($user)->postJson(self::INVOICES."/{$inv}/cancel", ['reason' => 'Wrong goods'])->assertOk();

        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/reverse", ['reason' => 'Wrong goods'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('10.0000', $this->onHand($product, $warehouse));
        $this->assertSame('500.0000', ProductCostPool::query()->where('product_id', $product->id)->sole()->total_value);
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'reserved')
            ->assertJsonPath('data.lines.0.quantity_dispatched', '0.0000')->assertJsonPath('data.lines.0.quantity_reserved', '6.0000');
        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/reverse", ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'ALREADY_REVERSED');
    }

    #[Test]
    public function fully_invoiced_orders_complete_and_rolled_back_failures_leave_no_trace(): void
    {
        [$order, $line, $user, $warehouse, $product] = $this->reservedOrder('6', '6');
        $d = $this->draftDispatch($user, $order, $line, '6')->json('data.id');

        // Someone else uses the stock behind our back: posting must fail atomically.
        DB::table('stock_balances')->where('product_id', $product->id)->update(['quantity_on_hand' => '1.0000']);
        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/post")->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK');
        $this->assertSame('draft', $this->getJson(self::DISPATCHES."/{$d}")->json('data.status'));
        $this->assertSame('0.0000', $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.quantity_dispatched'));
        $this->assertSame('6.0000', StockReservation::query()->sole()->outstanding()->toScale(4)->__toString());
        $this->assertSame(0, StockMovement::query()->where('movement_type', 'sales_dispatch')->count());
        DB::table('stock_balances')->where('product_id', $product->id)->update(['quantity_on_hand' => '6.0000']);

        $this->actingAs($user)->postJson(self::DISPATCHES."/{$d}/post")->assertOk();
        $dl = $this->getJson(self::DISPATCHES."/{$d}")->json('data.lines.0.id');
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/complete")->assertStatus(409);
        $this->actingAs($user)->postJson(self::INVOICES, ['sales_order_id' => $order, 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $dl, 'quantity' => '6']]])->assertCreated();
        $this->getJson(self::ORDERS."/{$order}")->assertJsonPath('data.status', 'invoiced');
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/complete")->assertOk()->assertJsonPath('data.status', 'completed');
        unset($warehouse);
    }

    #[Test]
    public function other_organisations_and_other_representatives_cannot_reach_fulfilment_documents(): void
    {
        [$order, $line, $user] = $this->reservedOrder();
        $d = $this->draftDispatch($user, $order, $line, '2')->json('data.id');

        $foreign = Organization::query()->create(['code' => 'OTH', 'name' => 'Other', 'base_currency' => 'LKR', 'timezone' => 'Asia/Colombo', 'is_active' => true]);
        $outsider = $this->userWithPermissions($this->allSales(), ['organization_id' => $foreign->id]);
        $this->actingAs($outsider)->getJson(self::DISPATCHES."/{$d}")->assertNotFound();
        $this->actingAs($outsider)->postJson(self::DISPATCHES."/{$d}/post")->assertNotFound();

        $rep = $this->userWithPermissions(array_diff($this->allSales(), [P::ORDERS_VIEW_ALL]));
        $this->rep($rep);
        $this->actingAs($rep)->getJson(self::DISPATCHES."/{$d}")->assertNotFound();
        $this->actingAs($rep)->getJson(self::DISPATCHES)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($rep)->postJson(self::DISPATCHES, ['sales_order_id' => $order, 'dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['order_line_id' => $line, 'quantity' => '1']]])->assertStatus(422);
    }
}
