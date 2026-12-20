<?php

namespace Tests\Feature\Imports;

use App\Modules\Identity\Models\User;
use App\Modules\Imports\ImportPermissions as P;
use App\Modules\Inventory\Models\ProductCostPool;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Tests\Feature\Purchasing\PurchasingTestCase;

/**
 * Fixtures for import tests: a foreign-currency (USD) supplier and order, users
 * holding import plus purchasing permissions, approved exchange rates and a
 * shipment taken through the real API.
 */
abstract class ImportsTestCase extends PurchasingTestCase
{
    protected const BASE = '/api/v1/imports';

    /** @return list<string> */
    protected function allImports(): array
    {
        return array_map(fn ($d) => $d->name, P::definitions());
    }

    protected function importer(array $extra = []): User
    {
        return $this->userWithPermissions(array_merge($this->allImports(), $this->allPurchasing(), $extra));
    }

    /** Records a rate with one user and approves it with another; returns the public id. */
    protected function approvedRate(string $currency, string $rate, string $type, ?User $maker = null, ?User $checker = null): string
    {
        $maker ??= $this->importer();
        $checker ??= $this->importer();
        $id = $this->actingAs($maker)->postJson(self::BASE.'/exchange-rates', [
            'currency_code' => $currency, 'rate' => $rate, 'effective_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'rate_type' => $type, 'source' => 'Central bank', 'reference' => 'T-'.$type,
        ])->assertCreated()->json('data.id');
        $this->actingAs($checker)->postJson(self::BASE."/exchange-rates/{$id}/approve")->assertOk();

        return $id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function shipmentPayload(string $supplierId, Warehouse $warehouse, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Container of parts',
            'supplier_id' => $supplierId,
            'destination_warehouse_id' => $warehouse->ulid,
            'shipment_type' => 'sea',
            'origin_country' => 'JP',
            'origin_port' => 'Yokohama',
            'destination_country' => 'LK',
            'destination_port' => 'Colombo',
            'estimated_arrival_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->addDays(20)->toDateString(),
        ], $overrides);
    }

    /**
     * A USD order of A (100 @ 5.00) and B (50 @ 10.00) and a draft shipment linked to it with both items.
     *
     * @return array{supplier: string, warehouse: Warehouse, products: array<string, Product>, order: string, lines: array<string, string>, maker: User, checker: User, shipment: string, poRate: string, items: array<string, string>}
     */
    protected function usdShipment(string $poRate = '300', bool $approve = false): array
    {
        $supplier = $this->activeSupplier('USD');
        $warehouse = $this->makeWarehouse('IMP'.random_int(100, 999));
        $a = $this->makeProduct('IMP-A'.random_int(1000, 9999));
        $b = $this->makeProduct('IMP-B'.random_int(1000, 9999));
        [$order, $buyer, $buyerChecker] = $this->approvedOrder($supplier, $warehouse, [[$a, '100', '5.00'], [$b, '50', '10.00']]);
        $lines = $this->lineIds($order, $buyer);

        $maker = $this->importer();
        $checker = $this->importer();
        $rate = $this->approvedRate('USD', $poRate, 'purchase_order');

        $shipment = $this->actingAs($maker)->postJson(self::BASE.'/shipments', $this->shipmentPayload($supplier, $warehouse))->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::BASE."/shipments/{$shipment}/purchase-orders", ['purchase_order_id' => $order, 'exchange_rate_id' => $rate])->assertOk();
        $items = [];
        foreach ([[$a, '100', '100'], [$b, '50', '300']] as [$product, $qty, $weight]) {
            $items[$product->part_number] = $this->actingAs($maker)->postJson(self::BASE."/shipments/{$shipment}/items", [
                'purchase_order_line_id' => $lines[$product->part_number], 'quantity_shipped' => $qty, 'weight_kg' => $weight,
            ])->assertCreated()->json('data.id');
        }

        if ($approve) {
            $this->actingAs($maker)->postJson(self::BASE."/shipments/{$shipment}/submit")->assertOk();
            $this->actingAs($checker)->postJson(self::BASE."/shipments/{$shipment}/approve")->assertOk();
        }

        return [
            'supplier' => $supplier, 'warehouse' => $warehouse, 'products' => ['A' => $a, 'B' => $b], 'order' => $order, 'lines' => $lines,
            'maker' => $maker, 'checker' => $checker, 'shipment' => $shipment, 'poRate' => $rate, 'items' => $items,
        ];
    }

    protected function move(string $shipment, User $actor, string $status, array $extra = []): void
    {
        $this->actingAs($actor)->postJson(self::BASE."/shipments/{$shipment}/transition", array_merge(['status' => $status], $extra))->assertOk()->assertJsonPath('data.status', $status);
    }

    /** Takes an approved shipment to "arrived". */
    protected function arrive(string $shipment, User $actor): void
    {
        $this->move($shipment, $actor, 'booked');
        $this->move($shipment, $actor, 'in_transit');
        $this->move($shipment, $actor, 'arrived');
    }

    /** Receipt of all (or the given) quantities through the Purchasing workflow, linked to the shipment before posting. */
    protected function receive(array $s, array $quantities = ['A' => '100', 'B' => '50']): string
    {
        $payload = $this->grnPayload($s['order'], array_map(
            fn (string $key) => [$s['lines'][$s['products'][$key]->part_number], $quantities[$key]],
            array_keys($quantities),
        ));
        $id = $this->approvedGrn($payload, $s['maker'], $s['checker']);
        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/receipts", ['goods_received_note_id' => $id])->assertOk();
        $this->actingAs($s['checker'])->postJson("/api/v1/purchasing/goods-received-notes/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted');

        return $id;
    }

    protected function costPool(Product $product): ProductCostPool
    {
        return ProductCostPool::query()->where('product_id', $product->id)->firstOrFail();
    }

    /**
     * Records a base-currency charge and has it reviewed by a second person.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function charge(array $s, string $categoryCode, string $amount, array $overrides = [], bool $review = true): string
    {
        $categories = $this->actingAs($s['maker'])->getJson(self::BASE.'/cost-categories')->assertOk()->json('data');
        $category = collect($categories)->firstWhere('code', $categoryCode);
        $id = $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/costs", array_merge([
            'category_id' => $category['id'],
            'description' => $category['name'],
            'cost_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'amount' => $amount,
            'currency_code' => 'LKR',
        ], $overrides))->assertCreated()->json('data.id');
        if ($review) {
            $this->actingAs($s['checker'])->postJson(self::BASE."/shipments/{$s['shipment']}/costs/{$id}/review", ['note' => 'Confirmed'])->assertOk();
        }

        return $id;
    }
}
