<?php

namespace Tests\Feature\Sales;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\SalesRepresentatives\Models\SalesRepresentative;
use App\Modules\Shared\Domain\Approval\ApprovalStatus;
use App\Modules\Shared\Support\Amounts;
use App\Modules\Warehouses\Models\Warehouse;
use Illuminate\Support\Str;
use Tests\Feature\Inventory\Concerns\BuildsInventory;
use Tests\TestCase;

/**
 * Fixtures for sales tests: customers, prices and users are created directly;
 * orders go through the real API.
 */
abstract class SalesTestCase extends TestCase
{
    use BuildsInventory;

    protected const ORDERS = '/api/v1/sales/orders';

    /** @return list<string> every sales permission */
    protected function allSales(): array
    {
        return array_map(fn ($d) => $d->name, P::definitions());
    }

    /** Office user with every sales permission (sees all customers). */
    protected function salesUser(array $without = []): User
    {
        return $this->userWithPermissions(array_values(array_diff($this->allSales(), $without)));
    }

    protected function customer(?SalesRepresentative $rep = null, string $limit = '100000.00', ApprovalStatus $status = ApprovalStatus::Active): Customer
    {
        static $n = 0;
        $n++;
        $customer = new Customer([
            'shop_name' => "Shop {$n}", 'owner_name' => "Owner {$n}", 'address_line1' => "{$n} Main Road", 'city' => 'Colombo', 'phone' => '0112345678',
        ]);
        $customer->forceFill([
            'organization_id' => $this->organization()->id,
            'code' => 'SHP-T'.str_pad((string) $n, 5, '0', STR_PAD_LEFT),
            'sales_representative_id' => $rep?->id,
            'credit_limit' => Amounts::parse($limit, 'LKR'),
            'currency_code' => 'LKR',
            'credit_period_days' => 30,
            'status' => $status,
        ])->save();

        return $customer->fresh();
    }

    protected function setPrice(Product $product, PriceType $type, string $amount, string $from = '2020-01-01'): void
    {
        $price = new ProductPrice(['price_type' => $type, 'amount' => Amounts::parse($amount, 'LKR'), 'currency_code' => 'LKR', 'effective_from' => $from]);
        $price->forceFill(['organization_id' => $product->organization_id, 'product_id' => $product->id])->save();
    }

    protected function pricedProduct(string $partNumber, string $wholesaleCredit = '100.00', string $wholesaleCash = '95.00', string $retail = '120.00'): Product
    {
        $product = $this->makeProduct($partNumber);
        $this->setPrice($product, PriceType::WholesaleCredit, $wholesaleCredit);
        $this->setPrice($product, PriceType::WholesaleCash, $wholesaleCash);
        $this->setPrice($product, PriceType::RetailCash, $retail);

        return $product;
    }

    /**
     * @param  list<array{0: Product, 1: string}>  $lines
     * @return array<string, mixed>
     */
    protected function orderPayload(Customer $customer, Warehouse $warehouse, array $lines, array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $customer->ulid,
            'warehouse_id' => $warehouse->ulid,
            'sales_channel' => 'wholesale',
            'payment_terms' => 'credit',
            'order_date' => \Illuminate\Support\Carbon::now('Asia/Colombo')->toDateString(),
            'lines' => array_map(fn (array $l) => ['product_id' => $l[0]->ulid, 'quantity' => $l[1]], $lines),
        ], $overrides);
    }

    /** @return array{0: string, 1: User, 2: User} order id, maker, checker */
    protected function approvedOrder(Customer $customer, Warehouse $warehouse, array $lines, array $overrides = []): array
    {
        $maker = $this->salesUser();
        $checker = $this->salesUser();
        $id = $this->actingAs($maker)->postJson(self::ORDERS, $this->orderPayload($customer, $warehouse, $lines, $overrides))->assertCreated()->json('data.id');
        $this->actingAs($maker)->postJson(self::ORDERS."/{$id}/submit")->assertOk();
        $this->actingAs($checker)->postJson(self::ORDERS."/{$id}/approve")->assertOk();

        return [$id, $maker, $checker];
    }

    protected function rep(?User $user = null): SalesRepresentative
    {
        $rep = $this->salesRepresentative();
        if ($user !== null) {
            $rep->forceFill(['user_id' => $user->id])->save();
        }

        return $rep;
    }

    protected function ulid(): string
    {
        return (string) Str::ulid();
    }
}
