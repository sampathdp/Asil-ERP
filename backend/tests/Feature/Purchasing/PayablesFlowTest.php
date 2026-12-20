<?php

namespace Tests\Feature\Purchasing;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Purchasing\PurchasingPermissions as P;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Suppliers\Models\SupplierAccount;
use App\Modules\Suppliers\Models\SupplierLedgerEntry;
use App\Modules\Suppliers\Services\SupplierBalances;
use PHPUnit\Framework\Attributes\Test;

class PayablesFlowTest extends PurchasingTestCase
{
    private const GRN = '/api/v1/purchasing/goods-received-notes';

    private const INV = '/api/v1/purchasing/supplier-invoices';

    private const PAY = '/api/v1/purchasing/supplier-payments';

    private const CN = '/api/v1/purchasing/supplier-credit-notes';

    /** @return array{0: string, 1: string, 2: array<string,string>, 3: User, 4: User, 5: string} supplier, order, lines, maker, checker, grn */
    private function received(string $qty = '100'): array
    {
        $supplier = $this->activeSupplier();
        $warehouse = $this->makeWarehouse('MAIN');
        $a = $this->makeProduct('INV-A');
        [$order, $maker, $checker] = $this->approvedOrder($supplier, $warehouse, [[$a, '100', '10.00']]);
        $lines = $this->lineIds($order, $maker);
        $grn = $this->approvedGrn($this->grnPayload($order, [[$lines['INV-A'], $qty]]), $maker, $checker);
        $this->actingAs($checker)->postJson(self::GRN."/{$grn}/post")->assertOk();

        return [$supplier, $order, $lines, $maker, $checker, $grn];
    }

    private function invoicePayload(string $supplier, string $order, string $grn, string $line, array $o = [], string $qty = '100', string $price = '10.00'): array
    {
        static $n = 0;

        return array_merge([
            'supplier_id' => $supplier,
            'purchase_order_id' => $order,
            'goods_received_note_ids' => [$grn],
            'invoice_number' => 'SI-'.(++$n).'-'.random_int(1000, 9999),
            'invoice_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'lines' => [['purchase_order_line_id' => $line, 'quantity' => $qty, 'unit_price' => $price]],
        ], $o);
    }

    private function postedInvoice(array $ctx, array $o = [], string $qty = '100'): string
    {
        [$supplier, $order, $lines, $maker, $checker, $grn] = $ctx;
        $id = $this->actingAs($maker)->postJson(self::INV, $this->invoicePayload($supplier, $order, $grn, $lines['INV-A'], $o, $qty))->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::INV."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::INV."/{$id}/approve")->assertOk();
        $this->actingAs($checker)->postJson(self::INV."/{$id}/post")->assertOk()->assertJsonPath('data.status', 'posted');

        return $id;
    }

    private function balance(string $supplier, $user): string
    {
        $account = SupplierAccount::query()->whereHas('supplier', fn ($q) => $q->where('ulid', $supplier))->firstOrFail();

        return Amounts::toJson(app(SupplierBalances::class)->balance($account))['amount'];
    }

    #[Test]
    public function matched_invoice_posts_once_to_the_ledger_and_can_be_reversed(): void
    {
        $ctx = $this->received();
        [$supplier, , , $maker, $checker] = $ctx;
        $id = $this->postedInvoice($ctx);

        $this->assertSame(1, SupplierLedgerEntry::query()->count());
        $this->assertSame('1000.0000', $this->balance($supplier, $checker));
        $this->actingAs($checker)->getJson(self::INV."/{$id}")->assertJsonPath('data.match_status', 'matched')->assertJsonPath('data.total.amount', '1000.0000');

        $this->actingAs($checker)->postJson(self::INV."/{$id}/post")->assertStatus(409);
        $this->assertSame(1, SupplierLedgerEntry::query()->count());

        $this->actingAs($checker)->postJson(self::INV."/{$id}/reverse", ['reason' => 'Wrong supplier invoice'])->assertOk()->assertJsonPath('data.status', 'reversed');
        $this->assertSame('0.0000', $this->balance($supplier, $checker));
        $this->assertTrue(AuditLog::query()->where('event', 'like', 'supplier_invoice.%')->exists());
    }

    #[Test]
    public function duplicate_invoice_numbers_are_refused_per_supplier(): void
    {
        [$supplier, $order, $lines, $maker, , $grn] = $ctx = $this->received();
        $payload = $this->invoicePayload($supplier, $order, $grn, $lines['INV-A'], ['invoice_number' => 'DUP-1']);
        $this->actingAs($maker)->postJson(self::INV, $payload)->assertCreated();
        $this->actingAs($maker)->postJson(self::INV, $payload)->assertStatus(409)->assertJsonPath('code', 'DUPLICATE_SUPPLIER_INVOICE');
    }

    #[Test]
    public function price_variance_needs_an_exception_reason_and_an_overquantity_is_flagged(): void
    {
        [$supplier, $order, $lines, $maker, $checker, $grn] = $this->received('60');
        $id = $this->actingAs($maker)->postJson(self::INV, $this->invoicePayload($supplier, $order, $grn, $lines['INV-A'], [], '60', '12.00'))->assertCreated()
            ->json('data.id');
        $this->actingAs($maker)->postJson(self::INV."/{$id}/submit")->assertOk()->assertJsonPath('data.match_status', 'matched_with_variance');
        $this->actingAs($checker)->postJson(self::INV."/{$id}/approve")->assertStatus(422);
        $this->actingAs($checker)->postJson(self::INV."/{$id}/approve", ['exception_reason' => 'Supplier price rise agreed by phone'])->assertOk();

        $over = $this->actingAs($maker)->postJson(self::INV, $this->invoicePayload($supplier, $order, $grn, $lines['INV-A'], [], '90'))->assertCreated()->json('data');
        $this->actingAs($maker)->postJson(self::INV."/{$over['id']}/submit")->assertOk();
        $codes = collect($this->actingAs($maker)->getJson(self::INV."/{$over['id']}")->json('data.matches'))->pluck('code');
        $this->assertTrue($codes->contains('QTY_EXCEEDS_RECEIVED'));
    }

    #[Test]
    public function maker_cannot_approve_their_own_invoice(): void
    {
        [$supplier, $order, $lines, $maker, , $grn] = $this->received();
        $id = $this->actingAs($maker)->postJson(self::INV, $this->invoicePayload($supplier, $order, $grn, $lines['INV-A']))->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::INV."/{$id}/submit")->assertOk();
        $this->actingAs($maker)->postJson(self::INV."/{$id}/approve")->assertStatus(403);
    }

    #[Test]
    public function payment_allocates_partially_settles_invoice_and_posts_once(): void
    {
        $ctx = $this->received();
        [$supplier, , , $maker, $checker] = $ctx;
        $inv = $this->postedInvoice($ctx);

        $pay = $this->actingAs($maker)->postJson(self::PAY, [
            'supplier_id' => $supplier, 'payment_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'amount' => '400.00', 'method' => 'bank_transfer',
            'bank_account_reference' => '123456789012', 'allocations' => [['invoice_id' => $inv, 'amount' => '400.00']],
        ])->assertCreated()->assertJsonPath('data.allocated_amount.amount', '400.0000')->json('data.id');

        // Cannot over-allocate the payment.
        $this->actingAs($maker)->postJson(self::PAY."/{$pay}/allocations", ['allocations' => [['invoice_id' => $inv, 'amount' => '1.00']]])->assertStatus(422);

        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/approve")->assertOk();
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/post")->assertStatus(409);

        $this->actingAs($checker)->getJson(self::INV."/{$inv}")->assertJsonPath('data.amount_settled.amount', '400.0000')->assertJsonPath('data.outstanding.amount', '600.0000')->assertJsonPath('data.status', 'partially_paid');
        $this->assertSame('600.0000', $this->balance($supplier, $checker));

        // Paying more than the invoice outstanding is refused.
        $pay2 = $this->actingAs($maker)->postJson(self::PAY, [
            'supplier_id' => $supplier, 'payment_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'amount' => '700.00', 'method' => 'cash',
        ])->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::PAY."/{$pay2}/allocations", ['allocations' => [['invoice_id' => $inv, 'amount' => '700.00']]])->assertStatus(422);

        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/reverse", ['reason' => 'Bank rejected'])->assertOk();
        $this->actingAs($checker)->getJson(self::INV."/{$inv}")->assertJsonPath('data.amount_settled.amount', '0.0000');
        $this->assertSame('1000.0000', $this->balance($supplier, $checker));
    }

    #[Test]
    public function advance_payment_keeps_the_unallocated_remainder(): void
    {
        $ctx = $this->received();
        [$supplier, , , $maker, $checker] = $ctx;
        $pay = $this->actingAs($maker)->postJson(self::PAY, [
            'supplier_id' => $supplier, 'payment_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'amount' => '250.00', 'method' => 'cash',
        ])->assertCreated()->assertJsonPath('data.unallocated_amount.amount', '250.0000')->json('data.id');
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/approve")->assertOk();
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/post")->assertOk();
        $this->assertSame('-250.0000', $this->balance($supplier, $checker));
        $this->actingAs($checker)->getJson(self::PAY.'?filter[unallocated]=1')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function cheque_posts_at_clearance_and_a_bounce_after_clearance_reverses_it(): void
    {
        $ctx = $this->received();
        [$supplier, , , $maker, $checker] = $ctx;
        $inv = $this->postedInvoice($ctx);
        $payload = fn () => [
            'supplier_id' => $supplier, 'payment_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'amount' => '300.00', 'method' => 'cheque',
            'cheque_number' => '000123', 'cheque_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'allocations' => [['invoice_id' => $inv, 'amount' => '300.00']],
        ];
        $pay = $this->actingAs($maker)->postJson(self::PAY, $payload())->assertCreated()->assertJsonPath('data.cheque_status', 'pending')->json('data.id');
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/approve")->assertOk();
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/post")->assertStatus(409);

        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/cheque/deposit")->assertOk()->assertJsonPath('data.cheque_status', 'deposited');
        $this->assertSame('1000.0000', $this->balance($supplier, $checker));
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/cheque/clear")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->assertSame('700.0000', $this->balance($supplier, $checker));

        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/cheque/bounce")->assertStatus(422);
        $this->actingAs($checker)->postJson(self::PAY."/{$pay}/cheque/bounce", ['reason' => 'Insufficient funds'])->assertOk();
        $this->assertSame('1000.0000', $this->balance($supplier, $checker));
        $this->actingAs($checker)->getJson(self::INV."/{$inv}")->assertJsonPath('data.amount_settled.amount', '0.0000');

        // A bounce before clearance releases the allocation without any ledger entry.
        $before = SupplierLedgerEntry::query()->count();
        $pay2 = $this->actingAs($maker)->postJson(self::PAY, $payload())->assertCreated()->json('data.id');
        $this->actingAs($checker)->postJson(self::PAY."/{$pay2}/approve")->assertOk();
        $this->actingAs($checker)->postJson(self::PAY."/{$pay2}/cheque/deposit")->assertOk();
        $this->actingAs($checker)->postJson(self::PAY."/{$pay2}/cheque/bounce", ['reason' => 'Stale cheque'])->assertOk();
        $this->assertSame($before, SupplierLedgerEntry::query()->count());
    }

    #[Test]
    public function bank_details_are_masked_without_the_permission(): void
    {
        $ctx = $this->received();
        [$supplier, , , $maker] = $ctx;
        $pay = $this->actingAs($maker)->postJson(self::PAY, [
            'supplier_id' => $supplier, 'payment_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'amount' => '10.00', 'method' => 'bank_transfer', 'bank_account_reference' => '123456789012',
        ])->assertCreated()->assertJsonPath('data.bank_account_reference', '123456789012')->json('data.id');

        $limited = $this->userWithPermissions([P::PAYMENTS_VIEW]);
        $shown = $this->actingAs($limited)->getJson(self::PAY."/{$pay}")->assertOk()->json('data.bank_account_reference');
        $this->assertNotSame('123456789012', $shown);
        $this->assertStringEndsWith('9012', $shown);
    }

    #[Test]
    public function credit_note_reduces_the_invoice_when_posted_and_is_reversible(): void
    {
        $ctx = $this->received();
        [$supplier, , , $maker, $checker] = $ctx;
        $inv = $this->postedInvoice($ctx);

        $cn = $this->actingAs($maker)->postJson(self::CN, [
            'supplier_id' => $supplier, 'supplier_invoice_id' => $inv, 'credit_note_number' => 'CN-77', 'reason_type' => 'price_correction',
            'credit_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['description' => 'Price correction', 'quantity' => '1', 'unit_price' => '150.00']],
        ])->assertCreated()->assertJsonPath('data.total.amount', '150.0000')->json('data.id');
        $this->actingAs($maker)->postJson(self::CN, [
            'supplier_id' => $supplier, 'credit_note_number' => 'CN-77', 'reason_type' => 'price_correction',
            'credit_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(), 'lines' => [['description' => 'dup', 'quantity' => '1', 'unit_price' => '1.00']],
        ])->assertStatus(409);

        $this->actingAs($maker)->postJson(self::CN."/{$cn}/submit")->assertOk();
        $this->actingAs($maker)->postJson(self::CN."/{$cn}/approve")->assertStatus(403);
        $this->actingAs($checker)->postJson(self::CN."/{$cn}/approve")->assertOk();
        $this->actingAs($checker)->postJson(self::CN."/{$cn}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $this->actingAs($checker)->postJson(self::CN."/{$cn}/post")->assertStatus(409);

        $this->actingAs($checker)->getJson(self::INV."/{$inv}")->assertJsonPath('data.amount_settled.amount', '150.0000')->assertJsonPath('data.outstanding.amount', '850.0000');
        $this->assertSame('850.0000', $this->balance($supplier, $checker));

        $this->actingAs($checker)->postJson(self::CN."/{$cn}/reverse", ['reason' => 'Issued in error'])->assertOk();
        $this->actingAs($checker)->getJson(self::INV."/{$inv}")->assertJsonPath('data.amount_settled.amount', '0.0000');
        $this->assertSame('1000.0000', $this->balance($supplier, $checker));
    }

    #[Test]
    public function other_organizations_cannot_see_payables_documents(): void
    {
        $ctx = $this->received();
        $inv = $this->postedInvoice($ctx);
        $outsider = $this->userWithPermissions($this->allPurchasing(), ['organization_id' => $this->otherOrganization()->id]);
        $this->actingAs($outsider)->getJson(self::INV."/{$inv}")->assertNotFound();
    }

    #[Test]
    public function every_report_runs_and_financial_reports_need_the_financial_permission(): void
    {
        $ctx = $this->received();
        [$supplier, , , , $checker] = $ctx;
        $this->postedInvoice($ctx);
        $base = '/api/v1/purchasing/reports/';

        foreach (['dashboard', 'purchase-orders', 'outstanding-orders', 'goods-received', 'pending-invoices', 'supplier-invoices', 'overdue-invoices', 'payables-ageing', 'supplier-payments', 'cheques', 'payables-by-supplier', 'supplier-purchases', 'price-variances', 'rejected-goods', 'credit-notes', 'monthly-purchases'] as $report) {
            $this->actingAs($checker)->getJson($base.$report)->assertOk();
        }
        $this->actingAs($checker)->getJson($base.'supplier-invoices')->assertJsonPath('meta.totals.total', '1000.0000')->assertJsonPath('meta.pagination.total', 1);
        $this->actingAs($checker)->getJson($base.'payables-by-supplier?filter[supplier_id]='.$supplier)->assertJsonPath('data.0.outstanding', '1000.0000');

        $limited = $this->userWithPermissions([P::REPORTS_VIEW]);
        $this->actingAs($limited)->getJson($base.'supplier-invoices')->assertForbidden();
        $this->actingAs($limited)->getJson($base.'purchase-orders')->assertOk()->assertJsonMissingPath('data.0.total');
        $nobody = $this->userWithPermissions([P::ORDERS_VIEW]);
        $this->actingAs($nobody)->getJson($base.'purchase-orders')->assertForbidden();
    }
}
