<?php

namespace Tests\Feature\Inventory;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Inventory\Actions\ManageStockAdjustments;
use App\Modules\Inventory\Enums\AdjustmentReason;
use App\Modules\Inventory\InventoryPermissions as INV;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use App\Modules\Warehouses\Enums\OpeningStockStatus;
use App\Modules\Warehouses\Models\OpeningStockBatch;
use App\Modules\Warehouses\Models\Warehouse;
use App\Modules\Warehouses\WarehousePermissions as WH;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

class OpeningStockPostingTest extends TestCase
{
    use BuildsInventory;

    #[Test]
    public function a_submitted_batch_is_reviewed_and_posted_atomically(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $bin = $this->makeLocation($warehouse, 'A1');
        $filter = $this->makeProduct('OF-100');
        $oil = $this->makeProduct('OIL-5W30', 'L');
        $batch = $this->submittedBatch($warehouse, [
            [$filter, '10', '250.5000', $bin],
            [$oil, '12.5', '1800'],
        ]);

        $this->actingAs($this->inventoryUser([WH::VIEW, INV::POST_OPENING_STOCK, INV::VIEW_COSTS, INV::VIEW_LEDGER]));

        $this->getJson("/api/v1/opening-stock-batches/{$batch->ulid}/posting-review")
            ->assertOk()
            ->assertJsonPath('data.can_post', true)
            ->assertJsonPath('data.line_count', 2)
            ->assertJsonPath('data.total_value.amount', '25005.0000') // 10 x 250.5 + 12.5 x 1800
            ->assertJsonPath('data.issues', []);

        $response = $this->withHeader('Idempotency-Key', $this->key())
            ->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")
            ->assertOk()
            ->assertJsonPath('data.status', 'posted');
        $this->assertMatchesRegularExpression('/^OPS-\d{4}-\d{5}$/', (string) $response->json('data.reference_number'));

        $this->assertSame('10.0000', $this->onHand($filter, $warehouse, $bin));
        $this->assertSame('12.5000', $this->onHand($oil, $warehouse));
        $this->assertSame(['quantity' => '10.0000', 'value' => '2505.0000'], $this->pool($filter));
        $this->assertSame(['quantity' => '12.5000', 'value' => '22500.0000'], $this->pool($oil));

        $posting = StockPosting::query()->where('source_ulid', $batch->ulid)->firstOrFail();
        $this->assertSame(2, $posting->movements()->count());
        $movement = StockMovement::query()->where('product_id', $filter->id)->firstOrFail();
        $this->assertSame('opening_stock', $movement->movement_type->value);
        $this->assertSame('10.0000', $movement->quantity_in);
        $this->assertSame('0.0000', $movement->quantity_out);
        $this->assertSame('250.5000', $movement->unit_cost);
        $this->assertSame('2505.0000', $movement->total_value);
        $this->assertSame('2026-12-01', $movement->transaction_date->toDateString());

        $this->getJson("/api/v1/stock-postings/{$posting->ulid}")
            ->assertOk()
            ->assertJsonPath('data.posting_type', 'opening_stock')
            ->assertJsonPath('data.source.type', 'opening_stock_batch')
            ->assertJsonPath('data.source.id', $batch->ulid)
            ->assertJsonPath('data.total_value.amount', '25005.0000')
            ->assertJsonCount(2, 'data.movements');

        $this->assertTrue(AuditLog::query()->where('event', 'opening_stock.posted')->where('auditable_ulid', $batch->ulid)->exists());
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function a_posted_batch_cannot_be_posted_again_edited_or_reopened(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('BP-1');
        $batch = $this->submittedBatch($warehouse, [[$product, '5', '100']]);
        $this->actingAs($this->inventoryUser([WH::VIEW, WH::PREPARE_OPENING_STOCK, WH::REVIEW_OPENING_STOCK, INV::POST_OPENING_STOCK]));

        $key = $this->key();
        $first = $this->withHeader('Idempotency-Key', $key)->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")->assertOk();
        // Same key: the stored response is replayed, nothing is posted twice.
        $this->withHeader('Idempotency-Key', $key)->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.reference_number', $first->json('data.reference_number'));
        // A different key: refused by the business rule.
        $this->withHeader('Idempotency-Key', $this->key())->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")
            ->assertStatus(422)->assertJsonPath('code', 'OPENING_STOCK_ALREADY_POSTED');

        $this->assertSame(1, StockPosting::query()->count());
        $this->assertSame('5.0000', $this->onHand($product, $warehouse));

        $line = $batch->lines()->firstOrFail();
        $this->putJson("/api/v1/opening-stock-batches/{$batch->ulid}/lines/{$line->ulid}", ['product_id' => $product->ulid, 'quantity' => '6'])
            ->assertStatus(422)->assertJsonPath('code', 'OPENING_STOCK_LOCKED');
        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/reopen", ['reason' => 'Change it'])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
    }

    #[Test]
    public function only_valid_submitted_batches_can_be_posted(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $noCost = $this->makeProduct('NC-1');
        $inactive = $this->makeProduct('IN-1');
        $batch = $this->submittedBatch($warehouse, [[$noCost, '5', null], [$inactive, '2', '10']]);
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($this->inventoryUser([INV::POST_OPENING_STOCK]));

        $review = $this->getJson("/api/v1/opening-stock-batches/{$batch->ulid}/posting-review")->assertOk()
            ->assertJsonPath('data.can_post', false);
        $codes = array_column($review->json('data.issues'), 'code');
        $this->assertContains('OPENING_STOCK_COST_REQUIRED', $codes);
        $this->assertContains('MASTER_DATA_INACTIVE', $codes);

        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")
            ->assertStatus(422)->assertJsonPath('code', 'OPENING_STOCK_COST_REQUIRED');
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(OpeningStockStatus::Submitted, $batch->fresh()?->status);

        // A draft batch is not ready for posting.
        $draft = $this->submittedBatch($warehouse, [[$noCost, '1', '5']]);
        $draft->forceFill(['status' => OpeningStockStatus::Draft])->save();
        $this->postJson("/api/v1/opening-stock-batches/{$draft->ulid}/post")
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');

        // A future as-of date is refused.
        $future = $this->submittedBatch($warehouse, [[$noCost, '1', '5']], \Illuminate\Support\Carbon::now('Asia/Colombo')->addDays(3)->toDateString());
        $this->postJson("/api/v1/opening-stock-batches/{$future->ulid}/post")
            ->assertStatus(422)->assertJsonPath('code', 'TRANSACTION_DATE_IN_FUTURE');
    }

    #[Test]
    public function the_same_product_and_location_receive_opening_stock_once_until_reversed(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $bin = $this->makeLocation($warehouse, 'B1');
        $product = $this->makeProduct('DUP-1');
        $this->stockIn($warehouse, $product, '4', '50', $bin);

        // Another location of the same warehouse is fine (staged counting).
        $other = $this->submittedBatch($warehouse, [[$product, '1', '50']]);
        $duplicate = $this->submittedBatch($warehouse, [[$product, '3', '50', $bin]]);

        $this->actingAs($this->inventoryUser([INV::POST_OPENING_STOCK, INV::REVERSE]));
        $this->postJson("/api/v1/opening-stock-batches/{$other->ulid}/post")->assertOk();
        $this->postJson("/api/v1/opening-stock-batches/{$duplicate->ulid}/post")
            ->assertStatus(422)->assertJsonPath('code', 'OPENING_STOCK_DUPLICATE');

        $first = OpeningStockBatch::query()->where('status', 'posted')->orderBy('id')->firstOrFail();
        $this->postJson("/api/v1/opening-stock-batches/{$first->ulid}/reverse", ['reason' => 'Counted twice'])->assertOk()
            ->assertJsonPath('data.status', 'reversed');
        $this->postJson("/api/v1/opening-stock-batches/{$duplicate->ulid}/post")->assertOk();
        $this->assertSame('3.0000', $this->onHand($product, $warehouse, $bin));
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function a_posted_batch_is_reversed_once_and_only_while_its_stock_is_there(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('REV-1');
        $batch = $this->stockIn($warehouse, $product, '10', '20');
        $this->actingAs($this->inventoryUser([INV::REVERSE, INV::VIEW_LEDGER]));

        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/reverse", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/reverse", ['reason' => 'Wrong warehouse'])
            ->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('0.0000', $this->onHand($product, $warehouse));
        $this->assertSame(['quantity' => '0.0000', 'value' => '0.0000'], $this->pool($product));

        $reversal = StockPosting::query()->where('posting_type', 'reversal')->firstOrFail();
        $this->assertMatchesRegularExpression('/^REV-\d{4}-\d{5}$/', $reversal->reference_number);
        $this->assertSame($batch->stock_posting_id, $reversal->reverses_posting_id);
        $original = StockPosting::query()->findOrFail($batch->stock_posting_id);
        $this->getJson("/api/v1/stock-postings/{$original->ulid}")
            ->assertOk()->assertJsonPath('data.reversed_by.reference_number', $reversal->reference_number);

        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/reverse", ['reason' => 'Again'])
            ->assertStatus(422)->assertJsonPath('code', 'ALREADY_REVERSED');

        // Stock that has been consumed cannot be un-received.
        $second = $this->makeProduct('REV-2');
        $consumed = $this->stockIn($warehouse, $second, '5', '10');
        $this->spendStock($warehouse, $second, '3');
        $this->postJson("/api/v1/opening-stock-batches/{$consumed->ulid}/reverse", ['reason' => 'Mistake'])
            ->assertStatus(422)->assertJsonPath('code', 'REVERSAL_INSUFFICIENT_STOCK');
        $this->assertSame('2.0000', $this->onHand($second, $warehouse));
        $this->assertLedgerReconciles();
    }

    #[Test]
    public function posting_needs_the_permission_and_the_record_in_scope(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PERM-1');
        $batch = $this->submittedBatch($warehouse, [[$product, '1', '1']]);

        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")->assertStatus(401);

        $this->actingAs($this->inventoryUser([WH::VIEW, WH::PREPARE_OPENING_STOCK, WH::REVIEW_OPENING_STOCK]));
        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")->assertStatus(403);
        $this->getJson("/api/v1/opening-stock-batches/{$batch->ulid}/posting-review")->assertStatus(403);

        // Another branch's user does not see the batch at all.
        $outlet = $this->branch('OUT1');
        $this->actingAs($this->inventoryUser([INV::POST_OPENING_STOCK], ['branch_id' => $outlet->id]));
        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")->assertStatus(404);

        // Another organisation's user neither.
        $other = Organization::factory()->create();
        $this->actingAs($this->inventoryUser([INV::POST_OPENING_STOCK], ['organization_id' => $other->id]));
        $this->postJson("/api/v1/opening-stock-batches/{$batch->ulid}/post")->assertStatus(404);

        $this->assertSame(0, StockMovement::query()->count());
    }

    private function spendStock(Warehouse $warehouse, Product $product, string $quantity): void
    {
        $creator = $this->inventoryUser([INV::ADJUSTMENTS_CREATE]);
        $approver = $this->inventoryUser([INV::ADJUSTMENTS_APPROVE]);
        $actions = app(ManageStockAdjustments::class);
        $adjustment = $actions->create($creator, $warehouse, \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), AdjustmentReason::Damaged, null);
        $actions->addLine($adjustment, ['product_id' => $product->ulid, 'direction' => 'decrease', 'quantity' => $quantity]);
        $actions->submit($creator, $adjustment);
        $actions->approve($approver, $adjustment);
    }
}
