<?php

namespace Tests\Feature\Sales;

use App\Modules\Products\Models\Product;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Warehouses\Models\Warehouse;
use PHPUnit\Framework\Attributes\Test;

class SalesReportTest extends SalesTestCase
{
    private const REPORTS = [
        'quotations', 'quotation-conversion', 'orders', 'pending-approval', 'open-orders', 'backorders', 'reservations',
        'picking', 'dispatches', 'dispatched-not-invoiced', 'invoices', 'sales-by-customer', 'sales-by-representative',
        'sales-by-channel', 'sales-by-product', 'monthly-sales', 'price-overrides', 'credit-overrides',
    ];

    /** One order taken all the way to an issued invoice, plus a second left reserved. */
    private function seedFlow(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->pricedProduct('RPT-A', '100.00');
        $this->stockIn($warehouse, $product, '20', '40.00');
        [$order, , $user] = $this->approvedOrder($this->customer(), $warehouse, [[$product, '5']]);
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $line = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');
        $this->actingAs($user)->postJson('/api/v1/sales/picks', ['sales_order_id' => $order])->assertCreated();
        $d = $this->actingAs($user)->postJson('/api/v1/sales/dispatches', ['sales_order_id' => $order, 'dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['order_line_id' => $line, 'quantity' => '5']]])->json('data.id');
        $this->actingAs($user)->postJson("/api/v1/sales/dispatches/{$d}/post")->assertOk();
        $dl = $this->getJson("/api/v1/sales/dispatches/{$d}")->json('data.lines.0.id');
        $inv = $this->actingAs($user)->postJson('/api/v1/sales/invoices', ['sales_order_id' => $order, 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $dl, 'quantity' => '3']]])->json('data.id');
        $this->actingAs($user)->postJson("/api/v1/sales/invoices/{$inv}/issue")->assertOk();

        $this->approvedOrder($this->customer(), $warehouse, [[$product, '2']]);
    }

    #[Test]
    public function every_report_runs_and_money_needs_the_financial_permission(): void
    {
        $this->seedFlow();
        $all = $this->userWithPermissions($this->allSales());
        foreach (self::REPORTS as $slug) {
            $this->actingAs($all)->getJson("/api/v1/sales/reports/{$slug}")->assertOk()->assertJsonStructure(['data', 'meta' => ['pagination', 'totals']]);
        }

        $this->actingAs($all)->getJson('/api/v1/sales/reports/invoices')->assertJsonPath('meta.totals.total', '300.0000')->assertJsonPath('data.0.total', '300.0000');
        $this->actingAs($all)->getJson('/api/v1/sales/reports/dispatched-not-invoiced')->assertJsonPath('data.0.quantity_uninvoiced', '2.0000')->assertJsonPath('meta.totals.uninvoiced_value', '200.0000');
        $this->actingAs($all)->getJson('/api/v1/sales/reports/backorders')->assertJsonCount(1, 'data');
        $this->actingAs($all)->getJson('/api/v1/sales/reports/sales-by-product')->assertJsonPath('data.0.part_number', 'RPT-A')->assertJsonPath('data.0.quantity', '3.0000');

        $noMoney = $this->userWithPermissions(array_diff($this->allSales(), [P::REPORTS_VIEW_FINANCIALS]));
        $r = $this->actingAs($noMoney)->getJson('/api/v1/sales/reports/invoices')->assertOk();
        $this->assertArrayNotHasKey('total', $r->json('data.0'));
        $r->assertJsonPath('meta.totals.total', null);

        $this->actingAs($this->userWithPermissions([P::ORDERS_VIEW]))->getJson('/api/v1/sales/reports/orders')->assertForbidden();
        $w = Warehouse::query()->firstOrFail();
        $p = Product::query()->firstOrFail();
        $pending = $this->actingAs($all)->postJson(self::ORDERS, $this->orderPayload($this->customer(), $w, [[$p, '1']]))->assertCreated()->json('data.id');
        $this->actingAs($all)->postJson(self::ORDERS."/{$pending}/submit")->assertOk();
        $this->actingAs($all)->getJson('/api/v1/sales/reports/pending-approval')->assertJsonCount(1, 'data');
        $this->actingAs($all)->getJson('/api/v1/sales/reports/dashboard')->assertJsonPath('data.orders_pending_approval', 1);
        $this->actingAs($all)->getJson('/api/v1/sales/reports/dashboard')->assertOk()->assertJsonPath('data.orders_ready_to_reserve', 1);
    }

    #[Test]
    public function a_representative_only_sees_their_own_documents_in_reports(): void
    {
        $this->seedFlow();
        $rep = $this->userWithPermissions(array_diff($this->allSales(), [P::ORDERS_VIEW_ALL]));
        $this->rep($rep);
        $this->actingAs($rep)->getJson('/api/v1/sales/reports/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($rep)->getJson('/api/v1/sales/reports/sales-by-customer')->assertOk()->assertJsonCount(0, 'data');
    }
}
