<?php

namespace Tests\Feature\CustomerReturns;

use App\Modules\CustomerReturns\CustomerReturnsPermissions as P;
use PHPUnit\Framework\Attributes\Test;

class CustomerReturnReportTest extends ReturnsTestCase
{
    private const REPORTS = [
        'returns', 'pending-approval', 'awaiting-receipt', 'awaiting-inspection', 'awaiting-disposal', 'returns-by-reason',
        'returns-by-customer', 'returns-by-product', 'monthly-returns', 'rejected-goods', 'dispositions', 'restocked-goods',
        'quarantine-stock', 'scrap-write-offs', 'credit-notes', 'uncredited-returns', 'warranty-claims', 'return-rate',
    ];

    #[Test]
    public function every_report_runs_and_money_needs_the_financial_permission(): void
    {
        $ctx = $this->issuedInvoice();
        $quarantine = $this->quarantine($ctx['warehouse']);
        [$id, $line] = $this->receivedReturn($ctx, '4');
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '1', 'dispositions' => [['disposition' => 'restock', 'quantity' => '2'], ['disposition' => 'quarantine', 'quantity' => '1', 'location_id' => $quarantine->ulid]]]]])->assertOk();
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/dispose")->assertOk();
        $this->actingAs($this->returnsUser())->postJson(self::NOTES, ['customer_return_id' => $id, 'credit_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['return_line_id' => $line, 'quantity' => '2']]])->assertCreated();

        $all = $this->returnsUser();
        foreach (self::REPORTS as $slug) {
            $this->actingAs($all)->getJson(self::RETURNS."/reports/{$slug}")->assertOk()->assertJsonStructure(['data', 'meta' => ['pagination', 'totals']]);
        }
        $this->actingAs($all)->getJson(self::RETURNS.'/reports/dashboard')->assertOk();
        $this->actingAs($all)->getJson(self::RETURNS.'/reports/restocked-goods')->assertJsonCount(1, 'data');
        $this->actingAs($all)->getJson(self::RETURNS.'/reports/uncredited-returns')->assertOk()->assertJsonCount(1, 'data');

        $noMoney = $this->returnsUser([P::REPORTS_VIEW_FINANCIALS]);
        $r = $this->actingAs($noMoney)->getJson(self::RETURNS.'/reports/returns')->assertOk();
        $this->assertArrayNotHasKey('total', $r->json('data.0') ?? []);
        $this->actingAs($this->userWithPermissions(['customer_returns.view']))->getJson(self::RETURNS.'/reports/returns')->assertForbidden();
    }
}
