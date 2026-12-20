<?php

namespace Tests\Feature\Sales;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Models\StockReservation;
use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\SalesPermissions as P;
use PHPUnit\Framework\Attributes\Test;

class SalesQuotationTest extends SalesTestCase
{
    private const QUOTES = '/api/v1/sales/quotations';

    /** @return array{0: string, 1: User, 2: User} */
    private function approvedQuotation(array $overrides = [], ?array $products = null): array
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('Q-A', '100.00');
        $maker = $this->salesUser();
        $checker = $this->salesUser();
        $payload = array_merge([
            'customer_id' => $this->customer()->ulid,
            'warehouse_id' => $warehouse->ulid,
            'sales_channel' => 'wholesale',
            'payment_terms' => 'credit',
            'quotation_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'lines' => [['product_id' => $a->ulid, 'quantity' => '5']],
        ], $overrides);
        $id = $this->actingAs($maker)->postJson(self::QUOTES, $payload)->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::QUOTES."/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

        return [$id, $maker, $checker];
    }

    #[Test]
    public function a_quotation_is_priced_numbered_and_given_the_default_validity(): void
    {
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->pricedProduct('Q-P', '100.00');
        $res = $this->actingAs($this->salesUser())->postJson(self::QUOTES, [
            'customer_id' => $this->customer()->ulid, 'warehouse_id' => $warehouse->ulid, 'sales_channel' => 'wholesale', 'payment_terms' => 'cash',
            'quotation_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'terms' => 'Payment within 7 days',
            'lines' => [['product_id' => $a->ulid, 'quantity' => '3']],
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.lines.0.unit_price', '95.0000')
            ->assertJsonPath('data.total', '285.0000')
            ->assertJsonPath('data.valid_until', \Illuminate\Support\Carbon::now('Asia/Colombo')->addDays(14)->toDateString());
        $this->assertStringStartsWith('QT-', $res->json('data.number'));
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, StockReservation::query()->count());
    }

    #[Test]
    public function the_workflow_needs_a_second_approver_and_follows_explicit_transitions(): void
    {
        [$id, $maker, $checker] = $this->approvedQuotation();

        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/accept")->assertStatus(422)->assertJsonPath('code', 'INVALID_STATE_TRANSITION');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/convert")->assertStatus(422);
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sent');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->getJson(self::QUOTES."/{$id}/approvals")->assertOk()->assertJsonCount(5, 'data');

        // Self-approval is refused on a fresh quotation.
        $warehouse = $this->makeWarehouse('SELF');
        $a = $this->pricedProduct('Q-SELF');
        $own = $this->actingAs($maker)->postJson(self::QUOTES, ['customer_id' => $this->customer()->ulid, 'warehouse_id' => $warehouse->ulid, 'sales_channel' => 'wholesale', 'payment_terms' => 'cash', 'quotation_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['product_id' => $a->ulid, 'quantity' => '1']]])->json('data.id');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$own}/submit")->assertOk();
        $this->actingAs($maker)->postJson(self::QUOTES."/{$own}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($checker)->postJson(self::QUOTES."/{$own}/reject", ['reason' => 'Prices too low'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->actingAs($checker)->postJson(self::QUOTES."/{$own}/submit")->assertStatus(422);
    }

    #[Test]
    public function an_approved_quotation_is_revised_with_a_traceable_revision_and_must_be_approved_again(): void
    {
        [$id, $maker, $checker] = $this->approvedQuotation();
        $before = $this->getJson(self::QUOTES."/{$id}")->json('data');
        $line = $before['lines'][0];

        $this->actingAs($maker)->putJson(self::QUOTES."/{$id}", ['customer_id' => $before['customer']['id'], 'warehouse_id' => $before['warehouse']['id'], 'sales_channel' => 'wholesale', 'payment_terms' => 'credit', 'quotation_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['product_id' => $this->pricedProduct('Q-X')->ulid, 'quantity' => '1']]])
            ->assertStatus(409)->assertJsonPath('code', 'QUOTATION_LOCKED');

        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/revise", ['reason' => 'Customer asked for 8 pieces'])->assertOk()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.revision_no', 1);
        $this->assertDatabaseHas('sales_quotation_revisions', ['revision_no' => 1, 'reason' => 'Customer asked for 8 pieces']);
        $this->actingAs($maker)->putJson(self::QUOTES."/{$id}", ['customer_id' => $before['customer']['id'], 'warehouse_id' => $before['warehouse']['id'], 'sales_channel' => 'wholesale', 'payment_terms' => 'credit', 'quotation_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['product_id' => $line['product']['id'], 'quantity' => '8']]])
            ->assertOk()->assertJsonPath('data.total', '800.0000');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::QUOTES."/{$id}/approve")->assertOk();
    }

    #[Test]
    public function conversion_keeps_the_quoted_prices_is_idempotent_and_creates_no_stock_movement(): void
    {
        [$id, $maker, $checker] = $this->approvedQuotation();
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/send")->assertOk();
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/accept")->assertOk();
        $product = Product::query()->where('part_number', 'Q-A')->sole();
        // The list price changes after quoting: the order must keep the quoted price.
        $this->setPrice($product, PriceType::WholesaleCredit, '500.00', \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString());

        $first = $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/convert")->assertCreated()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.lines.0.unit_price', '100.0000')->assertJsonPath('data.total', '500.0000');
        $second = $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/convert")->assertOk();
        $this->assertSame($first->json('data.id'), $second->json('data.id'));

        $this->assertDatabaseCount('sales_orders', 1);
        $this->getJson(self::QUOTES."/{$id}")->assertJsonPath('data.status', 'converted')->assertJsonPath('data.sales_order.id', $first->json('data.id'));
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(0, StockReservation::query()->count());

        // The converted order continues through the normal order workflow.
        $order = $first->json('data.id');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$order}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::ORDERS."/{$order}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    }

    #[Test]
    public function an_expired_quotation_cannot_be_accepted_or_converted_and_expiry_is_explicit(): void
    {
        [$id, $maker] = $this->approvedQuotation();
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/send")->assertOk();
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/expire")->assertStatus(409)->assertJsonPath('code', 'QUOTATION_NOT_EXPIRED');

        \DB::table('sales_quotations')->where('ulid', $id)->update(['valid_until' => \Illuminate\Support\Carbon::now('Asia/Colombo')->subDay()->toDateString()]);
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/accept")->assertStatus(409)->assertJsonPath('code', 'QUOTATION_EXPIRED');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/expire")->assertOk()->assertJsonPath('data.status', 'expired');
        $this->actingAs($maker)->postJson(self::QUOTES."/{$id}/convert")->assertStatus(422);
        $this->assertDatabaseCount('sales_orders', 0);
    }

    #[Test]
    public function quotations_respect_scope_and_permissions(): void
    {
        [$id] = $this->approvedQuotation();
        $repUser = $this->salesUser([P::ORDERS_VIEW_ALL]);
        $this->rep($repUser);
        $this->actingAs($repUser)->getJson(self::QUOTES."/{$id}")->assertNotFound();
        $this->actingAs($repUser)->getJson(self::QUOTES)->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->salesUser([P::QUOTATIONS_CONVERT]))->postJson(self::QUOTES."/{$id}/convert")->assertForbidden();
        $this->actingAs($this->salesUser([P::QUOTATIONS_CREATE]))->postJson(self::QUOTES, [])->assertForbidden();
        $this->actingAs($this->salesUser([P::ORDERS_VIEW_PRICES]))->getJson(self::QUOTES."/{$id}")->assertOk()->assertJsonPath('data.total', null);
    }
}
