<?php

namespace Tests\Feature\AccountsReceivable;

use App\Modules\AccessControl\Models\Role;
use App\Modules\AccountsReceivable\AccountsReceivablePermissions as AP;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\CustomerReturns\ReturnsTestCase;

/**
 * Fixtures for accounts-receivable tests. Invoices are built through the real sales API
 * (stock in, order, reserve, dispatch, invoice, issue), then posted to receivables.
 */
abstract class ArTestCase extends ReturnsTestCase
{
    protected const AR = '/api/v1/accounts-receivable';

    /** @return list<string> */
    protected function allAr(): array
    {
        return array_map(fn ($d) => $d->name, AP::definitions());
    }

    /** @param  list<string>  $without */
    protected function arUser(array $without = []): User
    {
        return $this->userWithPermissions(array_values(array_diff(array_merge($this->allSales(), $this->allReturns(), $this->allAr(), ['inventory.view_costs']), $without)));
    }

    protected function today(): string
    {
        return Carbon::now('Asia/Colombo')->toDateString();
    }

    /**
     * Issues an invoice of qty x price for a customer (not yet posted to receivables).
     *
     * @return array{invoice: string, line: string, user: User, total: string, warehouse: Warehouse}
     */
    protected function issuedFor(Customer $customer, string $quantity = '10', string $price = '100.00', ?Warehouse $warehouse = null): array
    {
        $warehouse ??= $this->makeWarehouse('W'.strtoupper(substr(uniqid(), -6)));
        $product = $this->pricedProduct('AR-'.substr(uniqid(), -6), $price);
        $this->stockIn($warehouse, $product, (string) ((int) $quantity + 5), '50.00');
        [$order, , $user] = $this->approvedOrder($customer, $warehouse, [[$product, $quantity]]);
        $this->actingAs($user)->postJson(self::ORDERS."/{$order}/reserve")->assertOk();
        $orderLine = $this->getJson(self::ORDERS."/{$order}")->json('data.lines.0.id');
        $dispatch = $this->actingAs($user)->postJson('/api/v1/sales/dispatches', ['sales_order_id' => $order, 'dispatch_date' => $this->today(), 'lines' => [['order_line_id' => $orderLine, 'quantity' => $quantity]]])->assertCreated()->json('data.id');
        $this->actingAs($user)->postJson("/api/v1/sales/dispatches/{$dispatch}/post")->assertOk();
        $dispatchLine = $this->getJson("/api/v1/sales/dispatches/{$dispatch}")->json('data.lines.0.id');
        $invoice = $this->actingAs($user)->postJson('/api/v1/sales/invoices', ['sales_order_id' => $order, 'invoice_date' => $this->today(), 'lines' => [['dispatch_line_id' => $dispatchLine, 'quantity' => $quantity]]])->assertCreated()->json('data.id');
        $this->actingAs($user)->postJson("/api/v1/sales/invoices/{$invoice}/issue")->assertOk();
        $line = $this->getJson("/api/v1/sales/invoices/{$invoice}")->json('data.lines.0.id');

        return ['invoice' => $invoice, 'line' => $line, 'user' => $user, 'total' => number_format((float) $quantity * (float) $price, 4, '.', ''), 'warehouse' => $warehouse];
    }

    /** Issues and posts an invoice. @return array{invoice: string, line: string, user: User, total: string, warehouse: Warehouse} */
    protected function postedFor(Customer $customer, string $quantity = '10', string $price = '100.00'): array
    {
        $ctx = $this->issuedFor($customer, $quantity, $price);
        $this->actingAs($this->arUser())->postJson(self::AR."/invoices/{$ctx['invoice']}/post")->assertCreated();

        return $ctx;
    }

    /** @param array<string, mixed> $extra */
    protected function payment(User $user, Customer $customer, string $amount, string $method = 'cash', array $extra = []): string
    {
        $payload = ['customer_id' => $customer->ulid, 'method' => $method, 'amount' => $amount, 'collection_date' => $this->today()] + $extra;

        return (string) $this->actingAs($user)->postJson(self::AR.'/payments', $payload)->assertCreated()->json('data.id');
    }

    /** Creates, submits and verifies a cash payment with two users. */
    protected function verifiedCash(Customer $customer, string $amount, array $allocations = []): string
    {
        $maker = $this->arUser();
        $id = $this->payment($maker, $customer, $amount, 'cash', $allocations === [] ? [] : ['allocations' => $allocations]);
        $this->actingAs($maker)->postJson(self::AR."/payments/{$id}/submit")->assertOk();
        $this->actingAs($this->arUser())->postJson(self::AR."/payments/{$id}/verify")->assertOk();

        return $id;
    }

    protected function balance(Customer $customer): string
    {
        $row = DB::selectOne("SELECT COALESCE(SUM(CASE WHEN direction='debit' THEN amount ELSE -amount END),0) AS b FROM customer_receivable_entries WHERE customer_id = ?", [$customer->id]);

        return number_format((float) $row->b, 4, '.', '');
    }

    protected function outstandingOf(string $invoiceUlid): string
    {
        $row = DB::table('customer_invoice_receivables')->whereIn('sales_invoice_id', DB::table('sales_invoices')->select('id')->where('ulid', $invoiceUlid))->first();

        return number_format((float) $row->total - (float) $row->settled_amount, 4, '.', '');
    }

    /**
     * Receives, inspects (restock), disposes and credits `qty` units of an issued invoice; returns the issued credit note id.
     *
     * @param  array<string, mixed>  $ctx
     */
    protected function issuedCreditNote(array $ctx, string $qty, ?User $issuer = null): string
    {
        [$id, $line] = $this->receivedReturn($ctx, $qty);
        $issuer ??= $this->returnsUser();
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '0', 'dispositions' => [['disposition' => 'restock', 'quantity' => $qty]]]]])->assertOk();
        $this->actingAs($this->returnsUser())->postJson(self::RETURNS."/{$id}/dispose")->assertOk();
        $note = $this->actingAs($issuer)->postJson(self::NOTES, ['customer_return_id' => $id, 'credit_date' => $this->today(), 'lines' => [['return_line_id' => $line, 'quantity' => $qty]]])->assertCreated()->json('data.id');
        $this->actingAs($issuer)->postJson(self::NOTES."/{$note}/issue")->assertOk();

        return (string) $note;
    }

    /** A user with every AR permission in ANOTHER organisation. */
    protected function foreignUser(): User
    {
        $organization = Organization::factory()->create(['code' => 'FX'.strtoupper(substr(md5((string) microtime(true)), 0, 6))]);
        $role = Role::query()->create(['name' => 'foreign_'.Str::lower(Str::random(8)), 'display_name' => 'Foreign '.Str::random(6), 'guard_name' => 'web']);
        $role->syncPermissions(array_merge($this->allAr(), $this->allSales()));
        $user = User::factory()->for($organization)->create();
        $user->assignRole($role->name);

        return $user->fresh();
    }
}
