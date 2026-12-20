<?php

namespace Tests\Feature\CustomerReturns;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as RP;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use Tests\Feature\Sales\SalesTestCase;

/**
 * Fixtures for customer-return tests. An issued invoice is built through the real sales API:
 * stock in at cost 50, sold at 100, dispatched, invoiced and issued.
 */
abstract class ReturnsTestCase extends SalesTestCase
{
    protected const RETURNS = '/api/v1/customer-returns';

    protected const NOTES = '/api/v1/customer-returns/credit-notes';

    /** @return list<string> */
    protected function allReturns(): array
    {
        return array_map(fn ($d) => $d->name, RP::definitions());
    }

    /** @param  list<string>  $without */
    protected function returnsUser(array $without = []): User
    {
        return $this->userWithPermissions(array_values(array_diff(array_merge($this->allSales(), $this->allReturns(), ['inventory.view_costs']), $without)));
    }

    protected function quarantine(Warehouse $warehouse, string $code = 'QUAR'): WarehouseLocation
    {
        $location = $this->makeLocation($warehouse, $code);
        $location->forceFill(['is_saleable' => false])->save();

        return $location;
    }

    /**
     * @return array{invoice: string, line: string, user: User, warehouse: Warehouse, product: Product, order: string}
     */
    protected function issuedInvoice(string $quantity = '10', string $stock = '20', string $cost = '50.00', string $price = '100.00', ?Warehouse $warehouse = null): array
    {
        $warehouse ??= $this->makeWarehouse('W'.strtoupper(substr(uniqid(), -6)));
        $product = $this->pricedProduct('RET-'.substr(uniqid(), -6), $price);
        $this->stockIn($warehouse, $product, $stock, $cost);
        [$order, , $user] = $this->approvedOrder($this->customer(), $warehouse, [[$product, $quantity]]);
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $orderLine = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');
        $dispatch = $this->actingAs($user)->postJson('/api/v1/sales/dispatches', ['sales_order_id' => $order, 'dispatch_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['order_line_id' => $orderLine, 'quantity' => $quantity]]])->assertCreated()->json('data.id');
        $this->actingAs($user)->postJson("/api/v1/sales/dispatches/{$dispatch}/post")->assertOk();
        $dispatchLine = $this->getJson("/api/v1/sales/dispatches/{$dispatch}")->json('data.lines.0.id');
        $invoice = $this->actingAs($user)->postJson('/api/v1/sales/invoices', ['sales_order_id' => $order, 'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['dispatch_line_id' => $dispatchLine, 'quantity' => $quantity]]])->assertCreated()->json('data.id');
        $this->actingAs($user)->postJson("/api/v1/sales/invoices/{$invoice}/issue")->assertOk();
        $line = $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.lines.0.id');

        return ['invoice' => $invoice, 'line' => $line, 'user' => $user, 'warehouse' => $warehouse, 'product' => $product, 'order' => $order];
    }

    protected function reasonId(User $user): string
    {
        return (string) $this->actingAs($user)->getJson(self::RETURNS.'/reasons')->assertOk()->json('data.0.id');
    }

    /** @return array<string, mixed> */
    protected function returnPayload(string $invoice, string $line, string $quantity, string $reason): array
    {
        return ['sales_invoice_id' => $invoice, 'return_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'notes' => 'Customer called', 'lines' => [['invoice_line_id' => $line, 'quantity' => $quantity, 'reason_id' => $reason]]];
    }

    /** Creates, submits, approves and receives a return; returns its id and line id. @return array{0: string, 1: string} */
    protected function receivedReturn(array $ctx, string $quantity, ?string $received = null): array
    {
        $maker = $this->returnsUser();
        $checker = $this->returnsUser();
        $id = $this->actingAs($maker)->postJson(self::RETURNS, $this->returnPayload($ctx['invoice'], $ctx['line'], $quantity, $this->reasonId($maker)))->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::RETURNS."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::RETURNS."/{$id}/approve")->assertOk();
        $line = $this->getJson(self::RETURNS."/{$id}")->json('data.lines.0.id');
        $this->actingAs($checker)->postJson(self::RETURNS."/{$id}/receive", ['lines' => [['id' => $line, 'quantity_received' => $received ?? $quantity]]])->assertOk();

        return [$id, $line];
    }

    protected function totalOnHand(Product $product, Warehouse $warehouse): string
    {
        return number_format((float) StockBalance::query()->where('product_id', $product->id)->where('warehouse_id', $warehouse->id)->sum('quantity_on_hand'), 4, '.', '');
    }

    protected function seedProduct(): Product
    {
        return Product::query()->firstOrFail();
    }
}
