<?php

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Actions\ManageStockTransfers;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Organization\Models\Branch;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

class InventoryReportTest extends TestCase
{
    use BuildsInventory;

    private Warehouse $main;

    private Warehouse $second;

    private Branch $outletBranch;

    private Product $pads;

    private Product $oil;

    private string $transferNumber;

    /**
     * Pads: 10 @ 100 in MAIN and 10 @ 130 in SEC (pool 20 / 2300), then 4 damaged in MAIN (-460).
     * Oil: 8 @ 12.5 in MAIN, 3 sent to SEC, 1 received so far (2 in transit, 25.0000).
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->outletBranch = $this->branch('OUT1');
        $this->main = $this->makeWarehouse('MAIN');
        $this->second = $this->makeWarehouse('SEC', $this->outletBranch);
        $this->pads = $this->makeProduct('PAD-1', 'PCS', null, '4790000000028');
        $this->oil = $this->makeProduct('OIL-1', 'L');

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00', 'Asia/Colombo'));
        $this->stockIn($this->main, $this->pads, '10', '100');
        $this->stockIn($this->second, $this->pads, '10', '130');
        $this->travelBack();

        $this->stockIn($this->main, $this->oil, '8', '12.5');

        $adjustments = app(ManageStockAdjustments::class);
        $creator = $this->inventoryUser([INV::ADJUSTMENTS_CREATE]);
        $adjustment = $adjustments->create($creator, $this->main, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), AdjustmentReason::Damaged, null);
        $adjustments->addLine($adjustment, ['product_id' => $this->pads->ulid, 'direction' => 'decrease', 'quantity' => '4']);
        $adjustments->submit($creator, $adjustment);
        $adjustments->approve($this->inventoryUser([INV::ADJUSTMENTS_APPROVE]), $adjustment);

        $transfers = app(ManageStockTransfers::class);
        $user = $this->inventoryUser([INV::TRANSFERS_CREATE]);
        $transfer = $transfers->create($user, $this->main, $this->second, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), null);
        $line = $transfers->addLine($transfer, ['product_id' => $this->oil->ulid, 'quantity' => '3']);
        $transfers->submit($user, $transfer);
        $transfers->approve($user, $transfer);
        $transfers->dispatch($user, $transfer);
        $transfers->receive($user, $transfer, [['line_id' => $line->ulid, 'quantity' => '1']], null);
        $this->transferNumber = $transfer->number;
    }

    #[Test]
    public function current_stock_and_valuation_include_stock_in_transit(): void
    {
        $this->actingAs($this->inventoryUser([INV::VIEW_REPORTS, INV::VIEW_COSTS]));

        $report = $this->getJson('/api/v1/inventory-reports/current-stock')->assertOk()
            ->assertJsonPath('meta.totals.products', 2)
            ->assertJsonPath('meta.totals.total_value.amount', '1940.0000');
        $oil = collect($report->json('data'))->firstWhere('product.part_number', 'OIL-1');
        $this->assertSame('6.0000', $oil['on_hand']);
        $this->assertSame('2.0000', $oil['in_transit']);
        $this->assertSame('8.0000', $oil['total_quantity']);
        $this->assertSame('12.5000', $oil['average_unit_cost']['amount']);
        $this->assertSame('100.0000', $oil['value']['amount']);

        $this->getJson('/api/v1/inventory-reports/current-stock?filter[barcode]=4790000000028')->assertOk()
            ->assertJsonPath('meta.totals.products', 1)
            ->assertJsonPath('data.0.on_hand', '16.0000')
            ->assertJsonPath('data.0.value.amount', '1840.0000');

        $this->getJson('/api/v1/inventory-reports/valuation')->assertOk()
            ->assertJsonPath('meta.totals.total_value.amount', '1940.0000')
            ->assertJsonPath('meta.totals.as_of', null);
        // As posted by the end of 10 December: only the pads opening stock.
        $this->getJson('/api/v1/inventory-reports/valuation?filter[as_of]=2026-12-10')->assertOk()
            ->assertJsonPath('meta.totals.products', 1)
            ->assertJsonPath('meta.totals.total_value.amount', '2300.0000')
            ->assertJsonPath('data.0.total_quantity', '20.0000');
        $this->getJson('/api/v1/inventory-reports/valuation?filter[as_of]=2026-12-09')->assertOk()
            ->assertJsonPath('meta.totals.products', 0);
    }

    #[Test]
    public function warehouse_location_and_movement_reports_respect_filters(): void
    {
        $this->actingAs($this->inventoryUser([INV::VIEW_REPORTS, INV::VIEW_COSTS]));

        $rows = $this->getJson("/api/v1/inventory-reports/warehouse-stock?filter[warehouse_id]={$this->main->ulid}")->assertOk()
            ->assertJsonPath('meta.totals.rows', 2)->json('data');
        $this->assertEqualsCanonicalizing(['PAD-1' => '6.0000', 'OIL-1' => '5.0000'], collect($rows)->mapWithKeys(fn ($r) => [$r['product']['part_number'] => $r['quantity_on_hand']])->all());

        $this->getJson("/api/v1/inventory-reports/location-stock?filter[warehouse_id]={$this->second->ulid}")->assertOk()
            ->assertJsonPath('meta.pagination.total', 2);

        $this->getJson("/api/v1/inventory-reports/movements?filter[product_id]={$this->oil->ulid}")->assertOk()
            ->assertJsonPath('meta.totals.rows', 3) // opening, transfer out, transfer in
            ->assertJsonPath('meta.totals.quantity_in', '9.0000')
            ->assertJsonPath('meta.totals.quantity_out', '3.0000');
        $this->getJson('/api/v1/inventory-reports/movements')->assertOk()
            ->assertJsonPath('meta.totals.quantity_in', null);
        $this->getJson('/api/v1/inventory-reports/movements?filter[movement_type]=adjustment_out')->assertOk()
            ->assertJsonPath('meta.totals.rows', 1);
        $this->getJson('/api/v1/inventory-reports/opening-stock')->assertOk()
            ->assertJsonPath('meta.totals.rows', 3);
    }

    #[Test]
    public function adjustment_and_transfer_reports_carry_values_and_outstanding_quantities(): void
    {
        $this->actingAs($this->inventoryUser([INV::VIEW_REPORTS, INV::VIEW_COSTS]));

        $this->getJson('/api/v1/inventory-reports/adjustments')->assertOk()
            ->assertJsonPath('meta.totals.rows', 1)
            ->assertJsonPath('meta.totals.decrease_value.amount', '460.0000')
            ->assertJsonPath('data.0.adjustment.reason', 'damaged')
            ->assertJsonPath('data.0.posted_value.amount', '460.0000');
        $this->getJson('/api/v1/inventory-reports/adjustments?filter[reason]=found')->assertOk()
            ->assertJsonPath('meta.totals.rows', 0);

        $this->getJson('/api/v1/inventory-reports/transfers')->assertOk()
            ->assertJsonPath('meta.totals.rows', 1)
            ->assertJsonPath('meta.totals.in_transit_value.amount', '25.0000')
            ->assertJsonPath('data.0.transfer.number', $this->transferNumber)
            ->assertJsonPath('data.0.outstanding_quantity', '2.0000');
    }

    #[Test]
    public function reports_need_permission_hide_costs_and_follow_branch_scope(): void
    {
        $this->actingAs($this->inventoryUser([INV::VIEW]));
        $this->getJson('/api/v1/inventory-reports/current-stock')->assertForbidden();

        // Without inventory.view_costs: quantities, no values; valuation refused.
        $this->actingAs($this->inventoryUser([INV::VIEW_REPORTS]));
        $this->getJson('/api/v1/inventory-reports/current-stock')->assertOk()
            ->assertJsonPath('meta.totals.total_value', null)
            ->assertJsonPath('data.0.value', null)
            ->assertJsonPath('data.0.average_unit_cost', null);
        $this->getJson('/api/v1/inventory-reports/valuation')->assertForbidden();

        // A branch-bound user reports on their own warehouses only.
        $this->actingAs($this->inventoryUser([INV::VIEW_REPORTS, INV::VIEW_COSTS], ['branch_id' => $this->outletBranch->id]));
        $rows = $this->getJson('/api/v1/inventory-reports/warehouse-stock')->assertOk()->json('data');
        $this->assertSame(['SEC'], array_values(array_unique(array_column(array_column($rows, 'warehouse'), 'code'))));
        $this->getJson('/api/v1/inventory-reports/adjustments')->assertOk()->assertJsonPath('meta.totals.rows', 0);
        $this->getJson('/api/v1/inventory-reports/transfers')->assertOk()->assertJsonPath('meta.totals.rows', 1); // destination side
        $this->getJson('/api/v1/inventory-reports/valuation?filter[as_of]=2026-12-10')->assertStatus(422);
    }
}
