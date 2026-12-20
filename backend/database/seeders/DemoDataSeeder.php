<?php

namespace Database\Seeders;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Identity\Enums\UserStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Organization;
use App\Modules\Products\Models\Product;
use Database\Seeders\Support\ApiRunner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LOCAL DEVELOPMENT ONLY: end-to-end demo data for ONE organisation and ONE branch (Head Office).
 *
 *   php artisan db:seed --class=DemoDataSeeder
 *
 * Everything goes through the real API (maker/checker users, real state machines), so stock,
 * cost pools, supplier ledgers and receivables are exactly what the application would produce.
 * Covers: master data, opening stock, purchasing (PO, GRN, invoice, payment), stock adjustment and
 * transfer, sales (quotation, order, reserve, pick, dispatch, invoice), accounts receivable
 * (cash, bank transfer, cheque, advance) and customer returns with a credit note.
 *
 * Not idempotent by design: it refuses to run twice (marker product BP-1001).
 */
class DemoDataSeeder extends Seeder
{
    private ApiRunner $api;

    private User $maker;

    private User $checker;

    private string $today;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('DemoDataSeeder may only run in local or testing environments.');
        }

        $organization = Organization::query()->where('code', config('erp.seed.organization_code'))->first()
            ?? throw new RuntimeException('Run FoundationSeeder first (php artisan migrate --seed).');

        if (Product::query()->where('organization_id', $organization->id)->where('part_number', 'BP-1001')->exists()) {
            $this->command?->warn('Demo data already present (product BP-1001); nothing to do.');

            return;
        }

        $this->today = Carbon::now('Asia/Colombo')->toDateString();
        $this->createUsers($organization);
        $this->api = new ApiRunner(app());

        // All or nothing: a failure part-way leaves no half-seeded data behind.
        \Illuminate\Support\Facades\DB::transaction(function (): void {
            $ids = $this->masterData();
            $this->openingStock($ids);
            $this->purchasing($ids);
            $this->inventoryOperations($ids);
            $this->sales($ids);
        });

        $this->command?->info('Demo data created. Sign in as demo.maker@autodiag.local or demo.checker@autodiag.local.');
    }

    // ------------------------------------------------------------------ users

    private function createUsers(Organization $organization): void
    {
        $password = (string) config('erp.seed.demo_password');
        if ($password === '') {
            $password = 'Ads-'.Str::password(16, symbols: false).'9a';
            $this->command?->warn("Generated demo password (shown once): {$password}");
        }

        $branch = Branch::query()->where('organization_id', $organization->id)->where('code', 'HO')->firstOrFail();

        foreach (['maker' => $organization, 'checker' => $organization] as $name => $org) {
            $email = "demo.{$name}@autodiag.local";
            $user = User::query()->firstOrNew(['email' => $email]);
            if (! $user->exists) {
                $user->fill(['name' => 'Demo '.ucfirst($name)]);
                $user->forceFill([
                    'organization_id' => $org->id,
                    'branch_id' => $branch->id,
                    'password' => $password,
                    'status' => UserStatus::Active,
                    'must_change_password' => false,
                    'email_verified_at' => now(),
                ])->save();
                $user->syncRoles([SystemRole::SuperAdmin->value]);
            }
            $this->{$name} = $user->fresh();
        }
    }

    // ------------------------------------------------------------- master data

    /** @return array<string, mixed> */
    private function masterData(): array
    {
        $a = $this->maker;
        $b = $this->checker;
        $ids = [];

        $branchUlid = Branch::query()->where('code', 'HO')->value('ulid');
        $unit = collect($this->api->get($a, '/api/v1/units-of-measure')['data'])->firstWhere('code', 'PCS')['id'];

        foreach (['BRK' => 'Brakes', 'FLT' => 'Filters', 'ENG' => 'Engine', 'ELC' => 'Electrical'] as $code => $name) {
            $existing = collect($this->api->get($a, '/api/v1/product-categories')['data'])->firstWhere('code', $code);
            $ids['cat'][$code] = $existing['id'] ?? $this->api->post($a, '/api/v1/product-categories', ['code' => $code, 'name' => $name])['data']['id'];
        }

        // Default return reasons are created on first read.
        $this->api->get($a, '/api/v1/customer-returns/reasons');

        $ids['wh'] = $this->api->post($a, '/api/v1/warehouses', [
            'code' => 'MAIN', 'name' => 'Main Warehouse', 'branch_id' => $branchUlid, 'city' => 'Colombo', 'district' => 'Colombo',
            'phone' => '0112345678', 'address_line1' => '10 Industrial Estate',
        ])['data']['id'];
        $ids['wh2'] = $this->api->post($a, '/api/v1/warehouses', [
            'code' => 'SHOP', 'name' => 'Showroom Store', 'branch_id' => $branchUlid, 'city' => 'Colombo', 'district' => 'Colombo',
        ])['data']['id'];
        foreach ([['A-01', 'Rack A-01', 'bin', true], ['A-02', 'Rack A-02', 'bin', true], ['QUAR', 'Quarantine', 'bin', false]] as [$code, $name, $type, $saleable]) {
            $ids['loc'][$code] = $this->api->post($a, "/api/v1/warehouses/{$ids['wh']}/locations", ['code' => $code, 'name' => $name, 'type' => $type, 'is_saleable' => $saleable])['data']['id'];
        }
        $ids['loc']['SHOP-1'] = $this->api->post($a, "/api/v1/warehouses/{$ids['wh2']}/locations", ['code' => 'SHOP-1', 'name' => 'Counter shelf', 'type' => 'bin'])['data']['id'];

        // part number, description, category, wholesale credit, wholesale cash, retail
        $catalog = [
            'BP-1001' => ['Brake pad set front - Toyota Axio', 'BRK', '4200.00', '4000.00', '4800.00'],
            'BP-1002' => ['Brake pad set rear - Toyota Axio', 'BRK', '3600.00', '3450.00', '4200.00'],
            'BD-2001' => ['Brake disc front - Honda Fit', 'BRK', '7800.00', '7500.00', '8900.00'],
            'OF-3001' => ['Oil filter - Suzuki Alto', 'FLT', '650.00', '620.00', '780.00'],
            'AF-3002' => ['Air filter - Toyota Premio', 'FLT', '1450.00', '1380.00', '1750.00'],
            'FF-3003' => ['Fuel filter - Nissan Sunny', 'FLT', '980.00', '940.00', '1180.00'],
            'SP-4001' => ['Spark plug NGK (each)', 'ENG', '780.00', '750.00', '920.00'],
            'TB-4002' => ['Timing belt - Toyota 1NZ', 'ENG', '5400.00', '5200.00', '6300.00'],
            'WP-4003' => ['Water pump - Honda Civic', 'ENG', '9800.00', '9400.00', '11500.00'],
            'BT-5001' => ['Battery 12V 45Ah', 'ELC', '18500.00', '17900.00', '21000.00'],
            'AL-5002' => ['Alternator - Toyota Vitz', 'ELC', '26500.00', '25500.00', '30000.00'],
            'HL-5003' => ['Headlamp bulb H4 (pair)', 'ELC', '1200.00', '1150.00', '1450.00'],
        ];
        foreach ($catalog as $part => [$description, $cat, $credit, $cash, $retail]) {
            $ids['p'][$part] = $this->api->post($a, '/api/v1/products', [
                'part_number' => $part, 'description' => $description, 'category_id' => $ids['cat'][$cat],
                'unit_of_measure_id' => $unit, 'barcode' => '47'.preg_replace('/\D/', '', $part).'0',
            ])['data']['id'];
            $this->api->post($a, "/api/v1/products/{$ids['p'][$part]}/prices", [
                'prices' => ['wholesale_credit' => $credit, 'wholesale_cash' => $cash, 'retail_cash' => $retail],
                'reason' => 'Initial price list',
            ]);
        }

        // Suppliers: create -> submit -> approve (other user) -> activate.
        $suppliers = [
            ['Lanka Auto Imports (Pvt) Ltd', 'PV 55021', 'LK', 'local', 'Colombo', 'bank_transfer', 'credit'],
            ['Kandy Parts Distributors', 'PV 77310', 'LK', 'local', 'Kandy', 'cheque', 'credit'],
        ];
        foreach ($suppliers as $i => [$name, $br, $country, $type, $city, $method, $terms]) {
            $id = $this->api->post($a, '/api/v1/suppliers', [
                'name' => $name, 'supplier_type' => $type, 'business_registration_number' => $br,
                'tax_registration_number' => 'TIN-'.(900000 + $i), 'contact_person' => 'Contact '.($i + 1),
                'email' => 'sales'.($i + 1).'@supplier.example', 'phone' => '011 234 56'.(70 + $i),
                'address_line1' => (12 + $i).' Main Street', 'city' => $city, 'country_code' => $country,
                'terms' => ['payment_terms_type' => $terms, 'credit_period_days' => 30, 'credit_limit' => '2000000.00', 'currency_code' => 'LKR', 'default_payment_method' => $method],
            ])['data']['id'];
            $this->api->post($a, "/api/v1/suppliers/{$id}/submit");
            $this->api->post($b, "/api/v1/suppliers/{$id}/approve");
            $this->api->post($b, "/api/v1/suppliers/{$id}/activate");
            $ids['sup'][$i] = $id;
        }

        // Sales representatives and customers.
        foreach ([['Nimal Perera', '901234567V', 'Kandy'], ['Ruwan Silva', '881234567V', 'Galle']] as $i => [$name, $nic, $city]) {
            $id = $this->api->post($a, '/api/v1/sales-representatives', [
                'name' => $name, 'nic_number' => $nic, 'phone' => '077123456'.$i, 'email' => 'rep'.($i + 1).'@autodiag.local',
                'address_line1' => (5 + $i).' Temple Road', 'city' => $city, 'district' => $city,
            ])['data']['id'];
            $this->activate($b, "/api/v1/sales-representatives/{$id}");
            $ids['rep'][$i] = $id;
        }

        $customers = [
            ['Lanka Auto Parts', 'Sunil Fernando', '781234567V', 0, '500000.00', 30],
            ['City Motors Garage', 'Kamal Jayasinghe', '801234567V', 0, '300000.00', 30],
            ['Galle Road Spares', 'Anura Weerasinghe', '751234567V', 1, '250000.00', 14],
            ['Southern Auto Care', 'Priyantha Gunawardena', '701234567V', 1, '150000.00', 14],
            ['Walk-in Cash Customer', 'Counter Sales', null, null, '0.00', 0],
        ];
        foreach ($customers as $i => [$shop, $owner, $nic, $rep, $limit, $days]) {
            $id = $this->api->post($a, '/api/v1/customers', array_filter([
                'shop_name' => $shop, 'owner_name' => $owner, 'owner_nic_number' => $nic, 'br_number' => 'PV '.(10000 + $i),
                'address_line1' => (40 + $i).' Galle Road', 'city' => 'Colombo', 'district' => 'Colombo',
                'phone' => '011234567'.$i, 'whatsapp_number' => '077123456'.$i, 'email' => 'shop'.($i + 1).'@customer.example',
                'sales_representative_id' => $rep === null ? null : $ids['rep'][$rep],
                'credit_limit' => $limit, 'credit_period_days' => $days,
            ], fn ($v) => $v !== null))['data']['id'];
            $this->activate($b, "/api/v1/customers/{$id}");
            $ids['cust'][$i] = $id;
        }

        return $ids;
    }

    /** Approve, then activate when approval alone does not make the record active. */
    private function activate(User $approver, string $base): void
    {
        $status = $this->api->post($approver, "{$base}/approve")['data']['status'] ?? null;
        if ($status !== 'active') {
            $this->api->post($approver, "{$base}/activate");
        }
    }

    // ----------------------------------------------------------- opening stock

    /** @param array<string, mixed> $ids */
    private function openingStock(array $ids): void
    {
        $batch = $this->api->post($this->maker, '/api/v1/opening-stock-batches', [
            'warehouse_id' => $ids['wh'], 'as_of_date' => Carbon::now('Asia/Colombo')->subDays(30)->toDateString(), 'notes' => 'Stock count at system go-live',
        ])['data']['id'];

        $lines = [['BP-1001', '40', '3000.00', 'A-01'], ['BP-1002', '30', '2500.00', 'A-01'], ['OF-3001', '120', '420.00', 'A-02'], ['SP-4001', '200', '520.00', 'A-02'], ['HL-5003', '60', '800.00', null]];
        foreach ($lines as [$part, $qty, $cost, $loc]) {
            $this->api->post($this->maker, "/api/v1/opening-stock-batches/{$batch}/lines", array_filter([
                'product_id' => $ids['p'][$part], 'quantity' => $qty, 'unit_cost' => $cost, 'location_id' => $loc === null ? null : $ids['loc'][$loc],
            ], fn ($v) => $v !== null));
        }
        $this->api->post($this->maker, "/api/v1/opening-stock-batches/{$batch}/submit");
        $this->api->post($this->checker, "/api/v1/opening-stock-batches/{$batch}/post");
    }

    // -------------------------------------------------------------- purchasing

    /** @param array<string, mixed> $ids */
    private function purchasing(array $ids): void
    {
        $a = $this->maker;
        $b = $this->checker;
        $po = '/api/v1/purchasing/purchase-orders';

        // PO 1: fully through receipt, invoice and part-payment.
        $order = $this->purchaseOrder($ids, 0, [['BD-2001', '30', '5200.00'], ['AF-3002', '80', '950.00'], ['TB-4002', '25', '3600.00'], ['BT-5001', '15', '13000.00']], approve: true);
        $lines = $this->poLines($order);
        $grn = $this->api->post($a, '/api/v1/purchasing/goods-received-notes', [
            'purchase_order_id' => $order, 'received_date' => $this->today, 'delivery_note_reference' => 'DN-7781',
            'lines' => [
                ['purchase_order_line_id' => $lines['BD-2001'], 'quantity_accepted' => '28', 'quantity_rejected' => '0', 'quantity_damaged' => '2', 'quantity_pending_inspection' => '0', 'inspection_notes' => 'Two discs cracked in transit'],
                ['purchase_order_line_id' => $lines['AF-3002'], 'quantity_accepted' => '80', 'quantity_rejected' => '0', 'quantity_damaged' => '0', 'quantity_pending_inspection' => '0'],
                ['purchase_order_line_id' => $lines['TB-4002'], 'quantity_accepted' => '25', 'quantity_rejected' => '0', 'quantity_damaged' => '0', 'quantity_pending_inspection' => '0'],
                ['purchase_order_line_id' => $lines['BT-5001'], 'quantity_accepted' => '15', 'quantity_rejected' => '0', 'quantity_damaged' => '0', 'quantity_pending_inspection' => '0'],
            ],
        ])['data']['id'];
        $this->api->post($a, "/api/v1/purchasing/goods-received-notes/{$grn}/submit");
        $this->api->post($b, "/api/v1/purchasing/goods-received-notes/{$grn}/approve");
        $this->api->post($b, "/api/v1/purchasing/goods-received-notes/{$grn}/post");

        $invoice = $this->api->post($a, '/api/v1/purchasing/supplier-invoices', [
            'supplier_id' => $ids['sup'][0], 'purchase_order_id' => $order, 'goods_received_note_ids' => [$grn],
            'invoice_number' => 'LAI-2026-0412', 'invoice_date' => $this->today,
            'lines' => [
                ['purchase_order_line_id' => $lines['BD-2001'], 'quantity' => '28', 'unit_price' => '5200.00'],
                ['purchase_order_line_id' => $lines['AF-3002'], 'quantity' => '80', 'unit_price' => '950.00'],
                ['purchase_order_line_id' => $lines['TB-4002'], 'quantity' => '25', 'unit_price' => '3600.00'],
                ['purchase_order_line_id' => $lines['BT-5001'], 'quantity' => '15', 'unit_price' => '13000.00'],
            ],
        ])['data']['id'];
        $this->api->post($a, "/api/v1/purchasing/supplier-invoices/{$invoice}/submit");
        $this->api->post($b, "/api/v1/purchasing/supplier-invoices/{$invoice}/approve");
        $this->api->post($b, "/api/v1/purchasing/supplier-invoices/{$invoice}/post");

        $payment = $this->api->post($a, '/api/v1/purchasing/supplier-payments', [
            'supplier_id' => $ids['sup'][0], 'payment_date' => $this->today, 'amount' => '300000.00', 'method' => 'bank_transfer',
            'bank_account_reference' => '123456789012', 'allocations' => [['invoice_id' => $invoice, 'amount' => '300000.00']],
        ])['data']['id'];
        $this->api->post($b, "/api/v1/purchasing/supplier-payments/{$payment}/approve");
        $this->api->post($b, "/api/v1/purchasing/supplier-payments/{$payment}/post");

        // PO 2: second supplier, partly received (the balance stays open).
        $order2 = $this->purchaseOrder($ids, 1, [['WP-4003', '20', '6800.00'], ['AL-5002', '10', '19000.00'], ['FF-3003', '60', '600.00']], approve: true);
        $lines2 = $this->poLines($order2);
        $grn2 = $this->api->post($a, '/api/v1/purchasing/goods-received-notes', [
            'purchase_order_id' => $order2, 'received_date' => $this->today, 'delivery_note_reference' => 'KPD-0098',
            'lines' => [
                ['purchase_order_line_id' => $lines2['WP-4003'], 'quantity_accepted' => '12', 'quantity_rejected' => '0', 'quantity_damaged' => '0', 'quantity_pending_inspection' => '0'],
                ['purchase_order_line_id' => $lines2['AL-5002'], 'quantity_accepted' => '10', 'quantity_rejected' => '0', 'quantity_damaged' => '0', 'quantity_pending_inspection' => '0'],
                ['purchase_order_line_id' => $lines2['FF-3003'], 'quantity_accepted' => '60', 'quantity_rejected' => '0', 'quantity_damaged' => '0', 'quantity_pending_inspection' => '0'],
            ],
        ])['data']['id'];
        $this->api->post($a, "/api/v1/purchasing/goods-received-notes/{$grn2}/submit");
        $this->api->post($b, "/api/v1/purchasing/goods-received-notes/{$grn2}/approve");
        $this->api->post($b, "/api/v1/purchasing/goods-received-notes/{$grn2}/post");

        // PO 3: waiting for approval; PO 4: draft; PO 5: approved, nothing received yet.
        $this->purchaseOrder($ids, 0, [['OF-3001', '200', '400.00']], approve: false, submit: true);
        $this->purchaseOrder($ids, 1, [['SP-4001', '300', '500.00']], approve: false, submit: false);
        $this->purchaseOrder($ids, 0, [['BP-1001', '60', '2950.00'], ['BP-1002', '40', '2450.00']], approve: true);
    }

    /**
     * @param  array<string, mixed>  $ids
     * @param  list<array{0: string, 1: string, 2: string}>  $lines
     */
    private function purchaseOrder(array $ids, int $supplier, array $lines, bool $approve, bool $submit = true): string
    {
        $base = '/api/v1/purchasing/purchase-orders';
        $id = $this->api->post($this->maker, $base, [
            'supplier_id' => $ids['sup'][$supplier], 'warehouse_id' => $ids['wh'], 'order_date' => $this->today,
            'expected_delivery_date' => Carbon::now('Asia/Colombo')->addDays(7)->toDateString(), 'supplier_reference' => 'QT-'.random_int(1000, 9999),
            'lines' => array_map(fn ($l) => ['product_id' => $ids['p'][$l[0]], 'quantity_ordered' => $l[1], 'unit_price' => $l[2]], $lines),
        ])['data']['id'];
        if ($submit || $approve) {
            $this->api->post($this->maker, "{$base}/{$id}/submit");
        }
        if ($approve) {
            $this->api->post($this->checker, "{$base}/{$id}/approve");
        }

        return $id;
    }

    /** @return array<string, string> PO line ids by part number */
    private function poLines(string $order): array
    {
        $lines = $this->api->get($this->maker, "/api/v1/purchasing/purchase-orders/{$order}")['data']['lines'];

        return collect($lines)->pluck('id', 'part_number')->all();
    }

    // ---------------------------------------------------- stock adjust / transfer

    /** @param array<string, mixed> $ids */
    private function inventoryOperations(array $ids): void
    {
        $adj = $this->api->post($this->maker, '/api/v1/stock-adjustments', [
            'warehouse_id' => $ids['wh'], 'transaction_date' => $this->today, 'reason' => 'count_variance', 'notes' => 'Monthly cycle count',
        ])['data']['id'];
        $this->api->post($this->maker, "/api/v1/stock-adjustments/{$adj}/lines", ['product_id' => $ids['p']['OF-3001'], 'direction' => 'decrease', 'quantity' => '3', 'location_id' => $ids['loc']['A-02']]);
        $this->api->post($this->maker, "/api/v1/stock-adjustments/{$adj}/lines", ['product_id' => $ids['p']['SP-4001'], 'direction' => 'increase', 'quantity' => '4', 'location_id' => $ids['loc']['A-02']]);
        $this->api->post($this->maker, "/api/v1/stock-adjustments/{$adj}/submit");
        $this->api->post($this->checker, "/api/v1/stock-adjustments/{$adj}/approve");

        $trf = $this->api->post($this->maker, '/api/v1/stock-transfers', [
            'source_warehouse_id' => $ids['wh'], 'destination_warehouse_id' => $ids['wh2'], 'transaction_date' => $this->today,
        ])['data']['id'];
        $line = $this->api->post($this->maker, "/api/v1/stock-transfers/{$trf}/lines", [
            'product_id' => $ids['p']['HL-5003'], 'destination_location_id' => $ids['loc']['SHOP-1'], 'quantity' => '20',
        ])['data']['id'];
        $this->api->post($this->maker, "/api/v1/stock-transfers/{$trf}/submit");
        $this->api->post($this->checker, "/api/v1/stock-transfers/{$trf}/approve");
        $this->api->post($this->maker, "/api/v1/stock-transfers/{$trf}/dispatch");
        $this->api->post($this->checker, "/api/v1/stock-transfers/{$trf}/receipts", ['lines' => [['line_id' => $line, 'quantity' => '20']]]);
    }

    // ------------------------------------------------------------------- sales

    /** @param array<string, mixed> $ids */
    private function sales(array $ids): void
    {
        $a = $this->maker;
        $b = $this->checker;
        $ar = '/api/v1/accounts-receivable';

        // Quotation -> accepted -> converted to an order -> approved.
        $quote = $this->api->post($a, '/api/v1/sales/quotations', [
            'customer_id' => $ids['cust'][0], 'warehouse_id' => $ids['wh'], 'sales_channel' => 'wholesale', 'payment_terms' => 'credit',
            'quotation_date' => $this->today,
            'lines' => [['product_id' => $ids['p']['BP-1001'], 'quantity' => '10'], ['product_id' => $ids['p']['OF-3001'], 'quantity' => '24']],
        ])['data']['id'];
        $this->api->post($a, "/api/v1/sales/quotations/{$quote}/submit");
        $this->api->post($b, "/api/v1/sales/quotations/{$quote}/approve");
        $this->api->post($a, "/api/v1/sales/quotations/{$quote}/send");
        $this->api->post($a, "/api/v1/sales/quotations/{$quote}/accept");
        $order1 = $this->api->post($a, "/api/v1/sales/quotations/{$quote}/convert")['data']['id'];
        $this->api->post($a, "/api/v1/sales/orders/{$order1}/submit");
        $this->api->post($b, "/api/v1/sales/orders/{$order1}/approve");
        $inv1 = $this->fulfil($order1, null, true);

        // Order 2: another credit customer, fully invoiced.
        $order2 = $this->approvedOrder($ids, 1, [['BD-2001', '6'], ['AF-3002', '12'], ['SP-4001', '40']]);
        $inv2 = $this->fulfil($order2, null, true);

        // Order 3: only 60% dispatched and invoiced; the rest stays open and reserved.
        $order3 = $this->approvedOrder($ids, 2, [['BT-5001', '5'], ['TB-4002', '4']]);
        $inv3 = $this->fulfil($order3, 0.6, true);

        // Order 4: cash customer, wholesale cash terms, invoiced.
        $order4 = $this->approvedOrder($ids, 4, [['HL-5003', '10'], ['BP-1002', '4']], ['payment_terms' => 'cash', 'sales_channel' => 'retail']);
        $inv4 = $this->fulfil($order4, null, true);

        // Order 5: reserved only. Order 6: approved only. Order 7: submitted. Order 8: draft.
        $o5 = $this->approvedOrder($ids, 3, [['WP-4003', '3']]);
        $this->api->post($a, "/api/v1/sales/orders/{$o5}/reserve");
        $this->approvedOrder($ids, 3, [['AL-5002', '2']]);
        $o7 = $this->orderDraft($ids, 2, [['FF-3003', '10']]);
        $this->api->post($a, "/api/v1/sales/orders/{$o7}/submit");
        $this->orderDraft($ids, 0, [['OF-3001', '30']]);

        // Collections.
        $this->payment($ids['cust'][0], '40000.00', 'cash', [], [['invoice_id' => $inv1, 'amount' => '40000.00']]);
        $this->payment($ids['cust'][1], '50000.00', 'bank_transfer', ['bank_name' => 'BOC', 'reference' => 'TRX-DEMO-1001', 'transfer_date' => $this->today, 'account_last4' => '4455'], [['invoice_id' => $inv2, 'amount' => '50000.00']]);
        $cheque = $this->payment($ids['cust'][2], '40000.00', 'cheque', ['cheque' => ['cheque_number' => '000451', 'bank_name' => 'Sampath', 'bank_branch' => 'Fort', 'cheque_date' => $this->today]], [['invoice_id' => $inv3, 'amount' => '40000.00']], verify: false);
        $chequeId = $this->api->get($a, "{$ar}/payments/{$cheque}")['data']['cheque']['id'];
        $this->api->post($b, "{$ar}/cheques/{$chequeId}/deposit", ['deposit_account' => 'Main A/C 001', 'deposit_reference' => 'DEP-DEMO-1', 'deposited_on' => $this->today]);
        $this->api->post($b, "{$ar}/cheques/{$chequeId}/clear", ['cleared_on' => $this->today]);
        // An advance (no invoice yet) and a pending slip awaiting verification.
        $this->payment($ids['cust'][3], '25000.00', 'cash', [], []);
        $this->payment($ids['cust'][4], '0', 'cash', [], [], skip: true);

        // Customer return against invoice 2: 2 brake discs come back, restocked, credit note issued and posted.
        $this->customerReturn($inv2);
    }

    /** @param array<string, mixed> $ids @param list<array{0: string, 1: string}> $lines */
    private function orderDraft(array $ids, int $customer, array $lines, array $overrides = []): string
    {
        return $this->api->post($this->maker, '/api/v1/sales/orders', array_merge([
            'customer_id' => $ids['cust'][$customer], 'warehouse_id' => $ids['wh'], 'sales_channel' => 'wholesale', 'payment_terms' => 'credit',
            'order_date' => $this->today,
            'lines' => array_map(fn ($l) => ['product_id' => $ids['p'][$l[0]], 'quantity' => $l[1]], $lines),
        ], $overrides))['data']['id'];
    }

    /** @param array<string, mixed> $ids @param list<array{0: string, 1: string}> $lines */
    private function approvedOrder(array $ids, int $customer, array $lines, array $overrides = []): string
    {
        $id = $this->orderDraft($ids, $customer, $lines, $overrides);
        $this->api->post($this->maker, "/api/v1/sales/orders/{$id}/submit");
        $this->api->post($this->checker, "/api/v1/sales/orders/{$id}/approve");

        return $id;
    }

    /**
     * Reserve, pick, dispatch and invoice an approved order. With $fraction the first dispatch
     * covers only that part of each line (the rest is dispatched and invoiced afterwards, too).
     * Returns the id of the first invoice, posted to receivables.
     */
    private function fulfil(string $order, ?float $fraction, bool $postToReceivables): string
    {
        $a = $this->maker;
        $this->api->post($a, "/api/v1/sales/orders/{$order}/reserve");

        $pick = $this->api->post($a, '/api/v1/sales/picks', ['sales_order_id' => $order])['data'];
        $this->api->post($a, "/api/v1/sales/picks/{$pick['id']}/confirm", [
            'lines' => array_map(fn ($l) => ['id' => $l['id'], 'quantity_picked' => $l['quantity_to_pick']], $pick['lines']),
        ]);

        $lines = $this->api->get($a, "/api/v1/sales/orders/{$order}")['data']['lines'];
        $dispatchLines = [];
        foreach ($lines as $line) {
            $reserved = (float) $line['quantity_reserved'];
            $quantity = $fraction === null ? (int) floor($reserved) : max(1, (int) floor($reserved * $fraction));
            if ($quantity > 0) {
                $dispatchLines[] = ['order_line_id' => $line['id'], 'quantity' => (string) $quantity];
            }
        }

        $dispatch = $this->api->post($a, '/api/v1/sales/dispatches', [
            'sales_order_id' => $order, 'dispatch_date' => $this->today, 'transport_method' => 'Company truck',
            'vehicle_number' => 'WP-1234', 'driver_name' => 'Kamal', 'delivery_reference' => 'DR-'.random_int(1000, 9999), 'lines' => $dispatchLines,
        ])['data']['id'];
        $this->api->post($a, "/api/v1/sales/dispatches/{$dispatch}/post");
        $items = $this->api->get($a, "/api/v1/sales/dispatches/{$dispatch}")['data']['lines'];

        $first = $this->api->post($a, '/api/v1/sales/invoices', [
            'sales_order_id' => $order, 'invoice_date' => $this->today,
            'lines' => array_map(fn ($l) => ['dispatch_line_id' => $l['id'], 'quantity' => $l['quantity']], $items),
        ])['data']['id'];
        $this->api->post($a, "/api/v1/sales/invoices/{$first}/issue");
        if ($postToReceivables) {
            $this->api->post($this->checker, "/api/v1/accounts-receivable/invoices/{$first}/post");
        }

        return (string) $first;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  list<array{invoice_id: string, amount: string}>  $allocations
     */
    private function payment(string $customer, string $amount, string $method, array $extra, array $allocations, bool $verify = true, bool $skip = false): string
    {
        if ($skip) {
            return '';
        }
        $ar = '/api/v1/accounts-receivable';
        $payload = ['customer_id' => $customer, 'method' => $method, 'amount' => $amount, 'collection_date' => $this->today] + $extra;
        if ($allocations !== []) {
            $payload['allocations'] = $allocations;
        }
        $id = $this->api->post($this->maker, "{$ar}/payments", $payload)['data']['id'];
        $this->api->post($this->maker, "{$ar}/payments/{$id}/submit");
        if ($verify) {
            $this->api->post($this->checker, "{$ar}/payments/{$id}/verify");
        } else {
            $this->api->post($this->checker, "{$ar}/payments/{$id}/verify");
        }

        return $id;
    }

    private function customerReturn(string $invoice): void
    {
        $a = $this->maker;
        $b = $this->checker;
        $returns = '/api/v1/customer-returns';

        $reason = $this->api->get($a, "{$returns}/reasons")['data'][0]['id'];
        $invoiceLine = $this->api->get($a, "/api/v1/sales/invoices/{$invoice}")['data']['lines'][0]['id'];

        $id = $this->api->post($a, $returns, [
            'sales_invoice_id' => $invoice, 'return_date' => $this->today, 'notes' => 'Customer reported wrong fitment',
            'lines' => [['invoice_line_id' => $invoiceLine, 'quantity' => '2', 'reason_id' => $reason]],
        ])['data']['id'];
        $this->api->post($a, "{$returns}/{$id}/submit");
        $this->api->post($b, "{$returns}/{$id}/approve");
        $line = $this->api->get($a, "{$returns}/{$id}")['data']['lines'][0]['id'];
        $this->api->post($b, "{$returns}/{$id}/receive", ['lines' => [['id' => $line, 'quantity_received' => '2']]]);
        $this->api->post($a, "{$returns}/{$id}/inspect", ['lines' => [['id' => $line, 'quantity_rejected' => '0', 'dispositions' => [['disposition' => 'restock', 'quantity' => '2']]]]]);
        $this->api->post($b, "{$returns}/{$id}/dispose");

        $note = $this->api->post($b, "{$returns}/credit-notes", [
            'customer_return_id' => $id, 'credit_date' => $this->today, 'lines' => [['return_line_id' => $line, 'quantity' => '2']],
        ])['data']['id'];
        $this->api->post($b, "{$returns}/credit-notes/{$note}/issue");
        $this->api->post($a, "/api/v1/accounts-receivable/credit-notes/{$note}/post");
    }
}
