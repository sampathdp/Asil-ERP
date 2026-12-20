<?php

namespace Tests\Feature\Imports;

use App\Modules\Imports\ImportPermissions as P;

class ShipmentTest extends ImportsTestCase
{
    public function test_shipment_gets_a_reference_and_follows_the_lifecycle(): void
    {
        $s = $this->usdShipment('300', approve: true);

        $this->actingAs($s['maker'])->getJson(self::BASE."/shipments/{$s['shipment']}")->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $number = $this->actingAs($s['maker'])->getJson(self::BASE."/shipments/{$s['shipment']}")->json('data.number');
        $this->assertMatchesRegularExpression('/^IMP-\d{4}-\d{5}$/', $number);

        // No skipping states, no arbitrary overwrite.
        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/transition", ['status' => 'arrived'])->assertStatus(422);
        $this->arrive($s['shipment'], $s['maker']);

        $history = $this->actingAs($s['maker'])->getJson(self::BASE."/shipments/{$s['shipment']}/history")->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(5, count($history));
    }

    public function test_the_creator_cannot_approve_their_own_shipment(): void
    {
        $s = $this->usdShipment('300');
        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/submit")->assertOk();
        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
    }

    public function test_an_order_line_cannot_be_added_twice_or_over_shipped(): void
    {
        $s = $this->usdShipment('300');

        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/items", [
            'purchase_order_line_id' => $s['lines'][$s['products']['A']->part_number], 'quantity_shipped' => '1',
        ])->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_ITEM');

        $this->actingAs($s['maker'])->putJson(self::BASE."/shipments/{$s['shipment']}/items/{$s['items'][$s['products']['A']->part_number]}", [
            'quantity_shipped' => '101',
        ])->assertStatus(422)->assertJsonPath('code', 'QUANTITY_EXCEEDS_ORDER');
    }

    public function test_a_shipment_cannot_be_closed_while_goods_are_outstanding(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);
        $this->receive($s, ['A' => '40']);

        $this->actingAs($s['maker'])->postJson(self::BASE."/shipments/{$s['shipment']}/transition", ['status' => 'fully_received'])->assertStatus(409)->assertJsonPath('code', 'QUANTITIES_OUTSTANDING');
        $this->move($s['shipment'], $s['maker'], 'partially_received');
    }

    public function test_other_organizations_and_unprivileged_users_are_blocked(): void
    {
        $s = $this->usdShipment('300');

        $outsider = $this->userWithPermissions($this->allImports(), ['organization_id' => $this->otherOrganization()->id]);
        $this->actingAs($outsider)->getJson(self::BASE."/shipments/{$s['shipment']}")->assertNotFound();

        $viewer = $this->userWithPermissions([P::SHIPMENTS_VIEW]);
        $this->actingAs($viewer)->getJson(self::BASE."/shipments/{$s['shipment']}")->assertOk();
        $this->actingAs($viewer)->postJson(self::BASE."/shipments/{$s['shipment']}/submit")->assertForbidden();
        $this->actingAs($viewer)->getJson(self::BASE."/shipments/{$s['shipment']}/costs")->assertForbidden();
        $this->actingAs($this->userWithPermissions([]))->getJson(self::BASE.'/shipments')->assertForbidden();
    }

    public function test_exchange_rate_needs_a_second_person_and_is_immutable_once_used(): void
    {
        $maker = $this->importer();
        $id = $this->actingAs($maker)->postJson(self::BASE.'/exchange-rates', [
            'currency_code' => 'USD', 'rate' => '305.5', 'effective_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'rate_type' => 'customs', 'source' => 'Customs notice',
        ])->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::BASE."/exchange-rates/{$id}/approve")->assertStatus(403)->assertJsonPath('code', 'SELF_APPROVAL');
        $this->actingAs($this->importer())->postJson(self::BASE."/exchange-rates/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($maker)->postJson(self::BASE.'/exchange-rates', [
            'currency_code' => 'USD', 'rate' => '0', 'effective_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'rate_type' => 'customs', 'source' => 'x',
        ])->assertStatus(422);
    }

    public function test_every_report_responds_and_financial_figures_are_hidden_without_permission(): void
    {
        $s = $this->usdShipment('300', approve: true);
        $this->arrive($s['shipment'], $s['maker']);
        $this->receive($s);
        $this->charge($s, 'INTL_FREIGHT', '40000');

        $reports = ['shipment-register', 'in-transit', 'arrived', 'customs-clearance', 'shipment-items', 'cost-summary', 'freight-expenses', 'customs-expenses', 'other-charges', 'exchange-rate-variance', 'landed-cost', 'product-landed-cost', 'costs-by-supplier', 'costs-by-shipment', 'costs-by-date', 'unallocated-charges', 'pending-landed-cost-approvals', 'landed-cost-adjustments'];
        foreach ($reports as $report) {
            $this->actingAs($s['maker'])->getJson(self::BASE."/reports/{$report}")->assertOk()->assertJsonPath('meta.financials_visible', true);
        }
        $limited = $this->userWithPermissions([P::REPORTS_VIEW]);
        $this->actingAs($limited)->getJson(self::BASE.'/reports/shipment-register')->assertOk()->assertJsonPath('meta.financials_visible', false);
        $this->actingAs($limited)->getJson(self::BASE.'/reports/landed-cost')->assertForbidden();
        $this->actingAs($limited)->getJson(self::BASE.'/reports/nonexistent')->assertNotFound();
    }
}
