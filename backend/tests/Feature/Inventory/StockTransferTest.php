<?php

namespace Tests\Feature\Inventory;

use App\Modules\Inventory\Actions\ManageStockTransfers;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\Models\WarehouseLocation;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

class StockTransferTest extends TestCase
{
    use BuildsInventory;

    private const ALL = [
        INV::TRANSFERS_VIEW, INV::TRANSFERS_CREATE, INV::TRANSFERS_APPROVE,
        INV::TRANSFERS_DISPATCH, INV::TRANSFERS_RECEIVE, INV::VIEW_COSTS,
    ];

    #[Test]
    public function a_transfer_moves_stock_through_dispatch_and_partial_receipts_without_changing_value(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $shelf = $this->makeLocation($main, 'S1');
        $outlet = $this->makeWarehouse('OUTW', $this->branch('OUT1'));
        $counter = $this->makeLocation($outlet, 'C1');
        $product = $this->makeProduct('TR-1');
        $this->stockIn($main, $product, '3', '33.3333', $shelf); // pool 3 / 99.9999
        $this->stockIn($outlet, $product, '7', '20'); // pool 10 / 239.9999: one average (24.0000) across warehouses

        $this->actingAs($this->inventoryUser(self::ALL));
        $created = $this->postJson('/api/v1/stock-transfers', [
            'source_warehouse_id' => $main->ulid,
            'destination_warehouse_id' => $outlet->ulid,
            'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
        ])->assertCreated()->assertJsonPath('data.status', 'draft');
        $id = (string) $created->json('data.id');
        $number = (string) $created->json('data.number');
        $this->assertMatchesRegularExpression('/^TRF-\d{4}-\d{5}$/', $number);

        $line = (string) $this->postJson("/api/v1/stock-transfers/{$id}/lines", [
            'product_id' => $product->ulid, 'source_location_id' => $shelf->ulid, 'destination_location_id' => $counter->ulid, 'quantity' => '3',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '1']]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->postJson("/api/v1/stock-transfers/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->postJson("/api/v1/stock-transfers/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk()
            ->assertJsonPath('data.status', 'dispatched')
            ->assertJsonPath('data.lines.0.dispatched_quantity', '3.0000')
            ->assertJsonPath('data.lines.0.dispatch_unit_cost.amount', '24.0000')
            ->assertJsonPath('data.lines.0.outstanding_quantity', '3.0000');
        $this->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertStatus(422)->assertJsonPath('code', 'TRANSFER_ALREADY_DISPATCHED');

        // In transit: gone from the source, not yet at the destination, value unchanged.
        $this->assertSame('0.0000', $this->onHand($product, $main, $shelf));
        $this->assertSame('0.0000', $this->onHand($product, $outlet, $counter));
        $this->assertSame(['quantity' => '10.0000', 'value' => '239.9999'], $this->pool($product));
        $this->assertLedgerReconciles();

        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '4']]])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSFER_OVER_RECEIPT');
        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '2']]])
            ->assertOk()->assertJsonPath('data.receipts.0.reference_number', "{$number}-R1");
        $this->getJson("/api/v1/stock-transfers/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'partially_received')
            ->assertJsonPath('data.lines.0.received_quantity', '2.0000')
            ->assertJsonPath('data.lines.0.outstanding_quantity', '1.0000');
        $this->assertSame('2.0000', $this->onHand($product, $outlet, $counter));

        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '1']]])
            ->assertOk()->assertJsonPath('data.receipts.1.reference_number', "{$number}-R2");
        $this->getJson("/api/v1/stock-transfers/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'received')
            ->assertJsonCount(2, 'data.receipts');
        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '1']]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

        $this->assertSame('3.0000', $this->onHand($product, $outlet, $counter));
        $this->assertSame(['quantity' => '10.0000', 'value' => '239.9999'], $this->pool($product));
        $types = StockMovement::query()->whereIn('movement_type', ['transfer_out', 'transfer_in'])->orderBy('id')->pluck('movement_type')->map->value->all();
        $this->assertSame(['transfer_out', 'transfer_in', 'transfer_in'], $types);
        $this->assertSame(3, StockPosting::query()->whereIn('posting_type', ['transfer_dispatch', 'transfer_receipt'])->count());
        foreach (['stock_transfer.created', 'stock_transfer.approved', 'stock_transfer.dispatched', 'stock_transfer.received'] as $event) {
            $this->assertDatabaseHas('audit_logs', ['event' => $event, 'auditable_ulid' => $id]);
        }
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function dispatching_more_than_is_on_hand_posts_nothing(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $other = $this->makeWarehouse('SEC');
        $enough = $this->makeProduct('EN-1');
        $short = $this->makeProduct('SH-1');
        $this->stockIn($main, $enough, '10', '5');
        $this->stockIn($main, $short, '1', '5');
        $transfer = $this->approved($main, $other, [[$enough, '4'], [$short, '2']]);

        $this->actingAs($this->inventoryUser(self::ALL));
        $this->postJson("/api/v1/stock-transfers/{$transfer->ulid}/dispatch")
            ->assertStatus(422)->assertJsonPath('code', 'INSUFFICIENT_STOCK')
            ->assertJsonValidationErrors('lines.1.quantity');

        $this->assertSame('approved', $transfer->fresh()?->status->value);
        $this->assertSame('10.0000', $this->onHand($enough, $main));
        $this->assertSame(0, StockMovement::query()->where('movement_type', 'transfer_out')->count());
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function a_transfer_closed_short_writes_the_shortage_off_at_the_dispatch_cost(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $other = $this->makeWarehouse('SEC');
        $product = $this->makeProduct('LS-1', 'L');
        $this->stockIn($main, $product, '10', '12.5'); // pool 10 / 125
        $transfer = $this->approved($main, $other, [[$product, '4.5']]);
        $actions = app(ManageStockTransfers::class);
        $user = $this->inventoryUser(self::ALL);
        $actions->dispatch($user, $transfer);
        $line = $transfer->lines()->firstOrFail();
        $actions->receive($user, $transfer, [['line_id' => $line->ulid, 'quantity' => '3']], null);

        $this->actingAs($this->inventoryUser([INV::TRANSFERS_VIEW, INV::TRANSFERS_RECEIVE]));
        $this->postJson("/api/v1/stock-transfers/{$transfer->ulid}/close-short", ['reason' => 'Damaged in transit'])->assertStatus(403);

        $this->actingAs($this->inventoryUser([INV::TRANSFERS_VIEW, INV::TRANSFERS_APPROVE, INV::VIEW_COSTS]));
        $this->postJson("/api/v1/stock-transfers/{$transfer->ulid}/close-short", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/stock-transfers/{$transfer->ulid}/close-short", ['reason' => 'Damaged in transit'])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed_short')
            ->assertJsonPath('data.lines.0.lost_quantity', '1.5000')
            ->assertJsonPath('data.lines.0.outstanding_quantity', '0.0000');

        $this->assertSame('5.5000', $this->onHand($product, $main));
        $this->assertSame('3.0000', $this->onHand($product, $other));
        $this->assertSame(['quantity' => '8.5000', 'value' => '106.2500'], $this->pool($product)); // 1.5 x 12.5 written off
        $loss = StockMovement::query()->where('movement_type', 'transfer_loss')->firstOrFail();
        $this->assertSame('1.5000', $loss->quantity_out);
        $this->assertSame('18.7500', $loss->total_value);
        $this->assertNull($loss->balance_quantity_after);
        $this->assertLedgerReconciles();

        $this->postJson("/api/v1/stock-transfers/{$transfer->ulid}/close-short", ['reason' => 'Again'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    }

    #[Test]
    public function documents_are_edited_only_before_submission_and_cancelled_only_before_dispatch(): void
    {
        $main = $this->makeWarehouse('MAIN');
        $a = $this->makeLocation($main, 'A');
        $b = $this->makeLocation($main, 'B');
        $product = $this->makeProduct('ED-1');
        $this->stockIn($main, $product, '5', '10', $a);
        $this->actingAs($this->inventoryUser(self::ALL));

        // Same warehouse is allowed between different locations only.
        $id = (string) $this->postJson('/api/v1/stock-transfers', [
            'source_warehouse_id' => $main->ulid, 'destination_warehouse_id' => $main->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/stock-transfers/{$id}/lines", ['product_id' => $product->ulid, 'source_location_id' => $a->ulid, 'destination_location_id' => $a->ulid, 'quantity' => '1'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSFER_SAME_LOCATION');
        $this->postJson("/api/v1/stock-transfers/{$id}/lines", ['product_id' => $product->ulid, 'source_location_id' => $a->ulid, 'destination_location_id' => $b->ulid, 'quantity' => '1.5'])
            ->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->postJson("/api/v1/stock-transfers/{$id}/submit")->assertStatus(422)->assertJsonPath('code', 'TRANSFER_EMPTY');
        $line = (string) $this->postJson("/api/v1/stock-transfers/{$id}/lines", ['product_id' => $product->ulid, 'source_location_id' => $a->ulid, 'destination_location_id' => $b->ulid, 'quantity' => '2'])
            ->assertCreated()->json('data.id');

        $this->postJson("/api/v1/stock-transfers/{$id}/submit")->assertOk();
        $this->putJson("/api/v1/stock-transfers/{$id}/lines/{$line}", ['product_id' => $product->ulid, 'quantity' => '3'])
            ->assertStatus(422)->assertJsonPath('code', 'TRANSFER_LOCKED');
        $this->postJson("/api/v1/stock-transfers/{$id}/reject", ['reason' => 'Use bin C'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->putJson("/api/v1/stock-transfers/{$id}/lines/{$line}", ['product_id' => $product->ulid, 'source_location_id' => $a->ulid, 'destination_location_id' => $b->ulid, 'quantity' => '3'])
            ->assertOk()->assertJsonPath('data.quantity', '3.0000');
        $this->postJson("/api/v1/stock-transfers/{$id}/submit")->assertOk();
        $this->postJson("/api/v1/stock-transfers/{$id}/approve")->assertOk();
        $this->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();
        $this->postJson("/api/v1/stock-transfers/{$id}/cancel", ['reason' => 'Too late'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '3']]])->assertOk();

        $this->assertSame('2.0000', $this->onHand($product, $main, $a));
        $this->assertSame('3.0000', $this->onHand($product, $main, $b));

        $cancelled = $this->approved($main, $main, [[$product, '1', $a, $b]]);
        $this->postJson("/api/v1/stock-transfers/{$cancelled->ulid}/cancel", ['reason' => 'Not needed'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function the_source_branch_dispatches_and_the_destination_branch_receives(): void
    {
        $headBranch = $this->branch('HO');
        $outletBranch = $this->branch('OUT1');
        $thirdBranch = $this->branch('OUT2');
        $main = $this->makeWarehouse('MAIN', $headBranch);
        $outlet = $this->makeWarehouse('OUTW', $outletBranch);
        $product = $this->makeProduct('BR-1');
        $this->stockIn($main, $product, '5', '10');

        $sender = $this->inventoryUser(self::ALL, ['branch_id' => $headBranch->id]);
        $receiver = $this->inventoryUser(self::ALL, ['branch_id' => $outletBranch->id]);
        $stranger = $this->inventoryUser(self::ALL, ['branch_id' => $thirdBranch->id]);

        // The destination branch cannot raise a transfer out of someone else's warehouse.
        $this->actingAs($receiver);
        $this->postJson('/api/v1/stock-transfers', ['source_warehouse_id' => $main->ulid, 'destination_warehouse_id' => $outlet->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('source_warehouse_id');

        $this->actingAs($sender);
        $id = (string) $this->postJson('/api/v1/stock-transfers', ['source_warehouse_id' => $main->ulid, 'destination_warehouse_id' => $outlet->ulid, 'transaction_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString()])
            ->assertCreated()->json('data.id');
        $line = (string) $this->postJson("/api/v1/stock-transfers/{$id}/lines", ['product_id' => $product->ulid, 'quantity' => '2'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/stock-transfers/{$id}/submit")->assertOk();

        $this->actingAs($receiver);
        $this->getJson("/api/v1/stock-transfers/{$id}")->assertOk();
        $this->postJson("/api/v1/stock-transfers/{$id}/approve")->assertStatus(403);

        $this->actingAs($sender);
        $this->postJson("/api/v1/stock-transfers/{$id}/approve")->assertOk();

        $this->actingAs($receiver);
        $this->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertStatus(403);

        $this->actingAs($sender);
        $this->postJson("/api/v1/stock-transfers/{$id}/dispatch")->assertOk();
        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '2']]])->assertStatus(403);

        $this->actingAs($stranger);
        $this->getJson("/api/v1/stock-transfers/{$id}")->assertStatus(404);
        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '2']]])->assertStatus(404);
        $this->assertSame([], $this->getJson('/api/v1/stock-transfers')->assertOk()->json('data'));

        $this->actingAs($receiver);
        $this->assertSame([$id], array_column($this->getJson('/api/v1/stock-transfers')->assertOk()->json('data'), 'id'));
        $this->postJson("/api/v1/stock-transfers/{$id}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '2']]])->assertOk();
        $this->assertSame('2.0000', $this->onHand($product, $outlet));

        // A viewer without inventory.view_costs sees no dispatch cost.
        $this->actingAs($this->inventoryUser([INV::TRANSFERS_VIEW]));
        $this->getJson("/api/v1/stock-transfers/{$id}")->assertOk()->assertJsonPath('data.lines.0.dispatch_unit_cost', null);
    }

    /**
     * @param  list<array{0: Product, 1: string, 2?: WarehouseLocation, 3?: WarehouseLocation}>  $lines
     */
    private function approved(Warehouse $source, Warehouse $destination, array $lines): StockTransfer
    {
        $actions = app(ManageStockTransfers::class);
        $user = $this->inventoryUser(self::ALL, ['organization_id' => $source->organization_id]);
        $transfer = $actions->create($user, $source, $destination, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), null);
        foreach ($lines as $line) {
            $actions->addLine($transfer, [
                'product_id' => $line[0]->ulid,
                'quantity' => $line[1],
                'source_location_id' => isset($line[2]) ? $line[2]->ulid : null,
                'destination_location_id' => isset($line[3]) ? $line[3]->ulid : null,
            ]);
        }
        $actions->submit($user, $transfer);

        return $actions->approve($user, $transfer);
    }
}
