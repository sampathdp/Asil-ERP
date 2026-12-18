<?php

namespace App\Modules\Pricing\Actions;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Organization\Models\Organization;
use App\Modules\Pricing\Enums\PriceType;
use App\Modules\Pricing\Models\ProductPrice;
use App\Modules\Pricing\Services\PriceResolver;
use App\Modules\Products\Models\Product;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use App\Modules\Shared\Support\Amounts;
use Illuminate\Support\Facades\DB;

/**
 * Adds a new version of one or more prices of a product.
 *
 * - Prices are in the organisation base currency and must be greater than 0.
 * - effective_from defaults to today and may not be in the past (business
 *   date in the organisation time zone); a future date schedules the price.
 * - Nothing is overwritten. Changes to one product are serialised by locking
 *   the product row, and audited with the previous current prices.
 */
final class SetProductPrices
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly PriceResolver $resolver,
    ) {}

    /**
     * @param  array<string, string>  $prices  price type value => decimal string
     * @return list<ProductPrice>
     */
    public function handle(OrganizationMember $actor, Product $product, array $prices, ?string $effectiveFrom, ?string $reason): array
    {
        return DB::transaction(function () use ($actor, $product, $prices, $effectiveFrom, $reason): array {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $organization = Organization::query()->findOrFail($product->organization_id);
            $today = $this->resolver->businessDate($organization->id);
            $effectiveFrom ??= $today;

            if ($effectiveFrom < $today) {
                throw new BusinessRuleViolation(
                    'Prices cannot be back-dated.',
                    'PRICE_BACKDATED',
                    ['effective_from' => ["Choose today ({$today}) or a later date."]],
                );
            }

            $previous = $this->resolver->currentFor([$product->id], $today)->get($product->id, collect());
            $created = [];
            $old = [];
            $new = [];

            foreach ($prices as $typeValue => $amount) {
                $type = PriceType::from($typeValue);
                $money = Amounts::parse($amount, $organization->base_currency);

                if (! $money->isPositive()) {
                    throw new BusinessRuleViolation('Prices must be greater than zero.', 'PRICE_NOT_POSITIVE', ["prices.{$typeValue}" => ['Enter a price greater than zero.']]);
                }

                $created[] = ProductPrice::query()->create([
                    'organization_id' => $organization->id,
                    'product_id' => $product->id,
                    'price_type' => $type,
                    'amount' => $money,
                    'effective_from' => $effectiveFrom,
                    'reason' => $reason,
                    'created_by' => (int) $actor->getAuthIdentifier(),
                ]);

                $old[$typeValue] = isset($previous[$typeValue]) ? (string) $previous[$typeValue]->amount->getAmount() : null;
                $new[$typeValue] = (string) $money->getAmount();
            }

            $this->audit->record('product.prices_changed', 'pricing', $product, $old, $new, array_filter([
                'effective_from' => $effectiveFrom,
                'currency' => $organization->base_currency,
                'reason' => $reason,
            ]));

            return $created;
        });
    }
}
