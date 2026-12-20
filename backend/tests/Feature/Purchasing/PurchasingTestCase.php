<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Identity\Models\User;
use App\Modules\Products\Models\Product;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Warehouses\Models\Warehouse;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\Feature\Suppliers\SupplierTestCase;

/**
 * Fixtures for purchasing tests: an active supplier (through the real
 * lifecycle), master data, and users holding purchasing permissions.
 */
abstract class PurchasingTestCase extends SupplierTestCase
{
    use BuildsInventory;

    /** Every purchasing permission except view_prices-free variants; for the person who runs the whole flow. */
    protected function allPurchasing(): array
    {
        return array_map(fn ($d) => $d->name, P::definitions());
    }

    protected function buyer(array $extra = []): User
    {
        return $this->userWithPermissions(array_merge($this->allPurchasing(), $extra));
    }

    /** A second person with every purchasing permission (the checker). */
    protected function checker(): User
    {
        return $this->buyer();
    }

    protected function activeSupplier(?string $currency = null): string
    {
        static $n = 0;
        $admin = $this->supplierAdmin();
        $overrides = ['name' => 'Supplier '.(++$n), 'business_registration_number' => 'BR-'.random_int(100000, 999999), 'email' => "s{$n}@example.test"];
        if ($currency !== null) {
            $overrides['terms'] = $this->terms(['currency_code' => $currency]);
        }
        $id = $this->register($admin, $overrides);
        $this->approved($admin, $id);
        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$id}/activate")->assertOk();

        return $id;
    }

    /**
     * @param  list<array{0: Product, 1: string, 2: string}>  $lines  product, quantity, unit price
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function orderPayload(string $supplierId, Warehouse $warehouse, array $lines, array $overrides = []): array
    {
        return array_merge([
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouse->ulid,
            'order_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'expected_delivery_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->addDays(7)->toDateString(),
            'supplier_reference' => 'QT-100',
            'lines' => array_map(fn (array $l) => ['product_id' => $l[0]->ulid, 'quantity_ordered' => $l[1], 'unit_price' => $l[2]], $lines),
        ], $overrides);
    }

    /**
     * Creates, submits and approves an order through the API (two different users).
     *
     * @param  list<array{0: Product, 1: string, 2: string}>  $lines
     * @return array{0: string, 1: User, 2: User} order id, maker, checker
     */
    protected function approvedOrder(string $supplierId, Warehouse $warehouse, array $lines, array $overrides = []): array
    {
        $maker = $this->buyer();
        $checker = $this->checker();
        $id = $this->actingAs($maker)->postJson('/api/v1/purchasing/purchase-orders', $this->orderPayload($supplierId, $warehouse, $lines, $overrides))
            ->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson("/api/v1/purchasing/purchase-orders/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson("/api/v1/purchasing/purchase-orders/{$id}/approve")->assertOk();

        return [$id, $maker, $checker];
    }

    private const GRN = '/api/v1/purchasing/goods-received-notes';

    /**
     * Order line ids by part number.
     *
     * @return array<string, string>
     */
    protected function lineIds(string $orderId, User $viewer): array
    {
        $lines = $this->actingAs($viewer)->getJson("/api/v1/purchasing/purchase-orders/{$orderId}")->json('data.lines');

        return collect($lines)->pluck('id', 'part_number')->all();
    }

    /**
     * @param  list<array{0: string, 1: string, 2?: string, 3?: string, 4?: string}>  $lines  PO line id, accepted, rejected, damaged, pending
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function grnPayload(string $orderId, array $lines, array $overrides = []): array
    {
        return array_merge([
            'purchase_order_id' => $orderId,
            'received_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'delivery_note_reference' => 'DN-1',
            'lines' => array_map(fn (array $l) => [
                'purchase_order_line_id' => $l[0],
                'quantity_accepted' => $l[1],
                'quantity_rejected' => $l[2] ?? '0',
                'quantity_damaged' => $l[3] ?? '0',
                'quantity_pending_inspection' => $l[4] ?? '0',
                'inspection_notes' => (($l[2] ?? '0') !== '0' || ($l[3] ?? '0') !== '0') ? 'Bent housing' : null,
            ], $lines),
        ], $overrides);
    }

    /** Creates, submits and approves a receipt (maker, then a different checker); returns its id. */
    protected function approvedGrn(array $payload, User $maker, User $checker): string
    {
        $id = $this->actingAs($maker)->postJson(self::GRN, $payload)->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::GRN."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::GRN."/{$id}/approve")->assertOk();

        return $id;
    }
}
