<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Inventory\Models\StockPosting;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Purchasing\Services\PurchasingNumbers;
use App\Modules\System\Enums\DocumentType;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

class PurchaseOrderTest extends PurchasingTestCase
{
    private const URL = '/api/v1/purchasing/purchase-orders';

    #[Test]
    public function a_draft_order_has_exact_totals_a_terms_snapshot_and_never_touches_stock(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->makeProduct('PO-A');
        $b = $this->makeProduct('PO-B');
        $buyer = $this->buyer();

        $payload = $this->orderPayload($supplier, $warehouse, [[$a, '3.0000', '19.9999'], [$b, '2', '10.00']]);
        $payload['lines'][0]['discount_amount'] = '0.5000';
        $payload['lines'][0]['tax_rate'] = '18';

        $res = $this->actingAs($buyer)->postJson(self::URL, $payload)->assertCreated();
        $res->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.currency_code', 'LKR')
            ->assertJsonPath('data.lines.0.subtotal.amount', '59.4997')   // 3 x 19.9999 = 59.9997 - 0.5
            ->assertJsonPath('data.lines.0.tax_amount.amount', '10.7099') // 59.4997 x 18% = 10.709946 -> 10.7099
            ->assertJsonPath('data.lines.0.total.amount', '70.2096')
            ->assertJsonPath('data.total.amount', '90.2096');
        $this->assertMatchesRegularExpression('/^PO-\d{4}-\d{6}$/', $res->json('data.number'));

        $order = PurchaseOrder::query()->where('ulid', $res->json('data.id'))->firstOrFail();
        $this->assertSame($this->model($supplier)->terms()->latest('effective_from')->value('id'), $order->supplier_terms_id);
        $this->assertSame(0, StockPosting::query()->count());
    }

    #[Test]
    public function only_an_active_supplier_can_be_used(): void
    {
        $admin = $this->supplierAdmin();
        $approvedOnly = $this->approved($admin, $this->register($admin, ['business_registration_number' => 'BR-APPR']));
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PO-X');

        $this->actingAs($this->buyer())->postJson(self::URL, $this->orderPayload($approvedOnly, $warehouse, [[$product, '1', '5']]))
            ->assertStatus(422)->assertJsonPath('code', 'SUPPLIER_NOT_USABLE');

        $active = $this->activeSupplier();
        $this->actingAs($admin)->postJson("/api/v1/suppliers/{$active}/deactivate", ['reason' => 'Paused'])->assertOk();
        $this->actingAs($this->buyer())->postJson(self::URL, $this->orderPayload($active, $warehouse, [[$product, '1', '5']]))
            ->assertStatus(422)->assertJsonPath('code', 'SUPPLIER_NOT_USABLE');
    }

    #[Test]
    public function approval_is_maker_checker_and_rejection_needs_a_reason(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PO-M');
        $maker = $this->buyer();
        $submitter = $this->buyer();
        $checker = $this->checker();

        $id = $this->actingAs($maker)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '5', '10']]))->json('data.id');
        $this->actingAs($submitter)->postJson(self::URL."/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');

        $this->actingAs($maker)->postJson(self::URL."/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($submitter)->postJson(self::URL."/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');

        $this->actingAs($checker)->postJson(self::URL."/{$id}/reject", [])->assertStatus(422);
        $this->actingAs($checker)->postJson(self::URL."/{$id}/reject", ['reason' => 'Price too high'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.status_reason', 'Price too high');

        $this->actingAs($maker)->putJson(self::URL."/{$id}", $this->orderPayload($supplier, $warehouse, [[$product, '5', '8']]))->assertOk();
        $this->actingAs($maker)->postJson(self::URL."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::URL."/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($checker)->postJson(self::URL."/{$id}/approve")->assertStatus(409);

        $actions = collect($this->actingAs($checker)->getJson(self::URL."/{$id}/approvals")->assertOk()->json('data'))->pluck('action')->all();
        $this->assertSame(['created', 'submitted', 'rejected', 'resubmitted', 'approved'], $actions);
    }

    #[Test]
    public function an_approved_order_is_locked_and_changes_only_through_an_approved_revision(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PO-R');
        [$id, $maker, $checker] = $this->approvedOrder($supplier, $warehouse, [[$product, '10', '5.00']]);

        $this->actingAs($maker)->putJson(self::URL."/{$id}", $this->orderPayload($supplier, $warehouse, [[$product, '99', '5']]))
            ->assertStatus(409)->assertJsonPath('code', 'PURCHASE_ORDER_LOCKED');

        $lineId = $this->actingAs($maker)->getJson(self::URL."/{$id}")->json('data.lines.0.id');
        $rev = $this->actingAs($maker)->postJson(self::URL."/{$id}/revisions", [
            'reason' => 'Supplier raised the price',
            'lines' => [['line_id' => $lineId, 'quantity_ordered' => '12', 'unit_price' => '6.00']],
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

        // The order is unchanged until approval.
        $this->actingAs($maker)->getJson(self::URL."/{$id}")->assertJsonPath('data.total.amount', '50.0000')->assertJsonPath('data.revision_no', 0);
        $this->actingAs($maker)->postJson(self::URL."/{$id}/revisions", ['reason' => 'again', 'lines' => [['line_id' => $lineId, 'quantity_ordered' => '13']]])
            ->assertStatus(409)->assertJsonPath('code', 'REVISION_PENDING');
        $this->actingAs($maker)->postJson(self::URL."/{$id}/revisions/{$rev}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');

        $this->actingAs($checker)->postJson(self::URL."/{$id}/revisions/{$rev}/approve")->assertOk()
            ->assertJsonPath('data.total.amount', '72.0000')->assertJsonPath('data.revision_no', 1)->assertJsonPath('data.lines.0.quantity_ordered', '12.0000');

        $revision = $this->actingAs($checker)->getJson(self::URL."/{$id}/revisions")->json('data.0');
        $this->assertSame('approved', $revision['status']);
        $this->assertSame('50.0000', $revision['before']['total']);
        $this->assertSame('72.0000', $revision['after']['total']);
        $this->assertSame('10.0000', $revision['before']['lines'][0]['quantity_ordered']);
    }

    #[Test]
    public function cancelling_an_approved_order_needs_a_reason_and_a_draft_can_be_cancelled_freely(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PO-C');
        [$id, $maker] = $this->approvedOrder($supplier, $warehouse, [[$product, '1', '5']]);

        $this->actingAs($maker)->postJson(self::URL."/{$id}/cancel", [])->assertStatus(422);
        $this->actingAs($maker)->postJson(self::URL."/{$id}/cancel", ['reason' => 'No longer needed'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->actingAs($maker)->postJson(self::URL."/{$id}/cancel", ['reason' => 'again'])->assertStatus(422);

        $draft = $this->actingAs($maker)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '1', '5']]))->json('data.id');
        $this->actingAs($maker)->postJson(self::URL."/{$draft}/cancel")->assertOk();
    }

    #[Test]
    public function prices_are_hidden_without_the_price_permission_and_other_organisations_get_404(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PO-V');
        [$id] = $this->approvedOrder($supplier, $warehouse, [[$product, '2', '5']]);

        $viewer = $this->userWithPermissions([P::ORDERS_VIEW]);
        $this->actingAs($viewer)->getJson(self::URL."/{$id}")->assertOk()
            ->assertJsonPath('data.total', null)->assertJsonPath('data.lines.0.unit_price', null)->assertJsonPath('data.lines.0.quantity_ordered', '2.0000');

        $nobody = $this->userWithPermissions([]);
        $this->actingAs($nobody)->getJson(self::URL)->assertForbidden();
        $this->actingAs($nobody)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '1', '5']]))->assertForbidden();

        $other = $this->otherOrganization();
        $outsider = $this->userWithPermissions($this->allPurchasing(), ['organization_id' => $other->id]);
        $this->actingAs($outsider)->getJson(self::URL."/{$id}")->assertNotFound();
        $this->actingAs($outsider)->postJson(self::URL."/{$id}/approve")->assertNotFound();
    }

    #[Test]
    public function branch_bound_users_see_only_orders_of_their_branch_warehouses(): void
    {
        $supplier = $this->activeSupplier();
        $ho = $this->makeWarehouse('HO-W', $this->branch('HO'));
        $kandy = $this->makeWarehouse('KDY-W', $this->branch('KDY'));
        $product = $this->makeProduct('PO-B1');
        [$hoOrder] = $this->approvedOrder($supplier, $ho, [[$product, '1', '5']]);
        [$kandyOrder] = $this->approvedOrder($supplier, $kandy, [[$product, '1', '5']]);

        $user = $this->userWithPermissions($this->allPurchasing(), ['branch_id' => $this->branch('KDY')->id]);
        $ids = collect($this->actingAs($user)->getJson(self::URL)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$kandyOrder], $ids);
        $this->actingAs($user)->getJson(self::URL."/{$hoOrder}")->assertNotFound();
        $this->actingAs($user)->postJson(self::URL, $this->orderPayload($supplier, $ho, [[$product, '1', '5']]))->assertStatus(422);
    }

    #[Test]
    public function validation_rejects_duplicate_products_bad_quantities_and_oversized_discounts(): void
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $product = $this->makeProduct('PO-D');
        $buyer = $this->buyer();

        $this->actingAs($buyer)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '1', '5'], [$product, '2', '5']]))->assertStatus(422);
        $this->actingAs($buyer)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '1.5', '5']]))->assertStatus(422);
        $this->actingAs($buyer)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '0', '5']]))->assertStatus(422);
        $bad = $this->orderPayload($supplier, $warehouse, [[$product, '1', '5']]);
        $bad['lines'][0]['discount_amount'] = '6.00';
        $this->actingAs($buyer)->postJson(self::URL, $bad)->assertStatus(422)->assertJsonPath('code', 'DISCOUNT_EXCEEDS_AMOUNT');
        $this->actingAs($buyer)->postJson(self::URL, $this->orderPayload($supplier, $warehouse, [[$product, '1', '5']], ['order_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->addDay()->toDateString()]))->assertStatus(422);
    }

    #[Test]
    public function purchasing_sequences_exist_for_every_organisation_on_first_use(): void
    {
        $other = $this->otherOrganization();
        $this->assertDatabaseMissing('document_sequences', ['organization_id' => $other->id, 'document_type' => 'purchase_order']);
        $service = app(PurchasingNumbers::class);
        $service->ensureSeries($other->id, DocumentType::PurchaseOrder);
        $service->ensureSeries($other->id, DocumentType::PurchaseOrder);
        $this->assertSame(1, DB::table('document_sequences')->where('organization_id', $other->id)->where('document_type', 'purchase_order')->count());
    }
}
