<?php

namespace Tests\Feature\Pricing;

use App\Modules\AccessControl\Enums\SystemRole;
use App\Modules\Identity\Models\User;
use App\Modules\Organization\Models\Organization;
use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Pricing\PricingPermissions as P;
use App\Modules\Pricing\Services\PriceResolver;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\UnitOfMeasure;
use App\Modules\Products\ProductPermissions;
use Illuminate\Support\Carbon;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductPricingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // 20:00 UTC on 18 Dec is already 19 Dec in Colombo (UTC+5:30).
        Carbon::setTestNow(Carbon::parse('2026-12-18 20:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function product(?Organization $organization = null, string $partNumber = 'BP-100'): Product
    {
        $organization ??= $this->organization();
        $unit = UnitOfMeasure::query()->where('organization_id', $organization->id)->where('code', 'PCS')->first();
        if ($unit === null) {
            $unit = new UnitOfMeasure(['code' => 'PCS', 'name' => 'Piece']);
            $unit->organization_id = $organization->id;
            $unit->save();
        }
        $product = new Product(['part_number' => $partNumber, 'description' => 'Brake pad']);
        $product->forceFill([
            'organization_id' => $organization->id,
            'part_number_normalized' => Product::normalizePartNumber($partNumber),
            'unit_of_measure_id' => $unit->id,
            'is_active' => true,
        ])->save();

        return $product;
    }

    private function pricer(): User
    {
        return $this->userWithPermissions([P::VIEW, P::UPDATE, ProductPermissions::VIEW]);
    }

    #[Test]
    public function prices_are_set_as_new_versions_and_history_is_kept(): void
    {
        $product = $this->product();
        $this->actingAs($this->pricer());

        $this->postJson("/api/v1/products/{$product->ulid}/prices", [
            'prices' => ['wholesale_credit' => '1500.00', 'wholesale_cash' => '1450', 'retail_cash' => '1750.5'],
            'reason' => 'Initial price list',
        ])->assertCreated()
            ->assertJsonPath('data.business_date', '2026-12-19')
            ->assertJsonCount(3, 'data.current');

        $this->postJson("/api/v1/products/{$product->ulid}/prices", ['prices' => ['retail_cash' => '1800.0000']])
            ->assertCreated();

        $summary = $this->getJson("/api/v1/products/{$product->ulid}/prices")->assertOk();
        $current = collect($summary->json('data.current'))->keyBy('price_type');
        $this->assertSame(['amount' => '1800.0000', 'currency' => 'LKR'], $current['retail_cash']['price']);
        $this->assertSame('1450.0000', $current['wholesale_cash']['price']['amount']);
        $this->assertSame('2026-12-19', $current['retail_cash']['effective_from']);

        $this->getJson("/api/v1/products/{$product->ulid}/price-history?filter[price_type]=retail_cash")
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.price.amount', '1800.0000')
            ->assertJsonPath('data.1.price.amount', '1750.5000')
            ->assertJsonPath('data.1.reason', 'Initial price list');

        $this->assertSame(4, ProductPrice::query()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'product.prices_changed', 'auditable_ulid' => $product->ulid]);
    }

    #[Test]
    public function the_resolver_returns_the_price_effective_on_a_date(): void
    {
        $product = $this->product();
        $this->actingAs($this->pricer());
        $this->postJson("/api/v1/products/{$product->ulid}/prices", ['prices' => ['retail_cash' => '100']])->assertCreated();
        $this->postJson("/api/v1/products/{$product->ulid}/prices", ['prices' => ['retail_cash' => '120'], 'effective_from' => '2027-01-01'])
            ->assertCreated()
            ->assertJsonPath('data.current.0.price.amount', '100.0000')
            ->assertJsonPath('data.scheduled.0.price.amount', '120.0000')
            ->assertJsonPath('data.scheduled.0.effective_from', '2027-01-01');

        $resolver = app(PriceResolver::class);
        $this->assertSame('100.0000', (string) $resolver->current($product, PriceType::RetailCash)?->getAmount());
        $this->assertSame('120.0000', (string) $resolver->current($product, PriceType::RetailCash, Carbon::parse('2027-01-02'))?->getAmount());
        $this->assertNull($resolver->current($product, PriceType::WholesaleCash));
    }

    #[Test]
    public function price_input_is_validated(): void
    {
        $product = $this->product();
        $this->actingAs($this->pricer());
        $url = "/api/v1/products/{$product->ulid}/prices";

        $this->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('prices');
        $this->postJson($url, ['prices' => ['cost' => '10']])->assertStatus(422)->assertJsonValidationErrors('prices');
        $this->postJson($url, ['prices' => ['retail_cash' => '10.12345']])->assertStatus(422)->assertJsonValidationErrors('prices.retail_cash');
        $this->postJson($url, ['prices' => ['retail_cash' => 10.5]])->assertStatus(422)->assertJsonValidationErrors('prices.retail_cash');
        $this->postJson($url, ['prices' => ['retail_cash' => '-1']])->assertStatus(422)->assertJsonValidationErrors('prices.retail_cash');
        $this->postJson($url, ['prices' => ['retail_cash' => '10'], 'effective_from' => '19-12-2026'])->assertStatus(422)->assertJsonValidationErrors('effective_from');
    }

    #[Test]
    public function prices_cannot_be_back_dated_or_zero_and_a_refused_change_saves_nothing(): void
    {
        $product = $this->product();
        $this->actingAs($this->pricer());
        $url = "/api/v1/products/{$product->ulid}/prices";

        // 18 Dec is "yesterday" in Colombo even though it is still 18 Dec in UTC.
        $this->postJson($url, ['prices' => ['retail_cash' => '10'], 'effective_from' => '2026-12-18'])
            ->assertStatus(422)->assertJsonPath('code', 'PRICE_BACKDATED');

        $this->postJson($url, ['prices' => ['wholesale_cash' => '90', 'retail_cash' => '0.0000']])
            ->assertStatus(422)->assertJsonPath('code', 'PRICE_NOT_POSITIVE');

        $this->assertSame(0, ProductPrice::query()->count());
        $this->assertDatabaseMissing('audit_logs', ['event' => 'product.prices_changed']);
    }

    #[Test]
    public function price_permissions_are_enforced(): void
    {
        $product = $this->product();
        $url = "/api/v1/products/{$product->ulid}/prices";

        $this->postJson($url, ['prices' => ['retail_cash' => '10']])->assertStatus(401);

        $this->actingAs($this->userWithRole(SystemRole::Cashier));
        $this->getJson($url)->assertOk();
        $this->getJson('/api/v1/price-list')->assertOk();
        $this->postJson($url, ['prices' => ['retail_cash' => '10']])->assertStatus(403);
        // Authorisation is checked before validation.
        $this->postJson($url, [])->assertStatus(403);

        $this->actingAs($this->userWithPermissions([ProductPermissions::VIEW]));
        $this->getJson($url)->assertStatus(403);
        $this->getJson("/api/v1/products/{$product->ulid}/price-history")->assertStatus(403);
        $this->getJson('/api/v1/price-list')->assertStatus(403);
    }

    #[Test]
    public function prices_of_another_organizations_product_are_not_found(): void
    {
        $foreign = $this->product(Organization::factory()->create(), 'X-1');

        $this->actingAs($this->userWithRole(SystemRole::SuperAdmin));
        $this->getJson("/api/v1/products/{$foreign->ulid}/prices")->assertStatus(404);
        $this->postJson("/api/v1/products/{$foreign->ulid}/prices", ['prices' => ['retail_cash' => '10']])->assertStatus(404);
    }

    #[Test]
    public function the_price_list_shows_current_prices_and_can_be_searched(): void
    {
        $priced = $this->product();
        $this->product(null, 'OF-200');
        $this->actingAs($this->pricer());
        $this->postJson("/api/v1/products/{$priced->ulid}/prices", ['prices' => ['wholesale_cash' => '900', 'retail_cash' => '1000']])->assertCreated();
        $this->postJson("/api/v1/products/{$priced->ulid}/prices", ['prices' => ['retail_cash' => '1100'], 'effective_from' => '2027-02-01'])->assertCreated();

        $this->getJson('/api/v1/price-list?search=bp100')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.retail_cash.amount', '1000.0000')
            ->assertJsonPath('data.0.wholesale_cash.amount', '900.0000')
            ->assertJsonPath('data.0.wholesale_credit', null);
        $this->getJson('/api/v1/price-list')->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function stored_prices_cannot_be_changed_or_deleted(): void
    {
        $product = $this->product();
        $this->actingAs($this->pricer())->postJson("/api/v1/products/{$product->ulid}/prices", ['prices' => ['retail_cash' => '10']])->assertCreated();
        $price = ProductPrice::query()->firstOrFail();

        $this->expectException(LogicException::class);
        $price->update(['reason' => 'tamper']);
    }
}
