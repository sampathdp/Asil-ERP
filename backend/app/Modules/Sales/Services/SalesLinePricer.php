<?php

namespace App\Modules\Sales\Services;

use App\Modules\Pricing\Services\PriceResolver;
use App\Modules\Products\Models\Product;
use App\Modules\Sales\Enums\PaymentTerms;
use App\Modules\Sales\Enums\SalesChannel;
use App\Modules\Sales\SalesPermissions as P;
use App\Modules\Shared\Contracts\OrganizationMember;
use App\Modules\Shared\Exceptions\BusinessRuleViolation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;

/**
 * Turns one requested line into a priced snapshot: product details, the list
 * price for the channel and payment terms on the document date, and an
 * optional permitted override. Used by orders and quotations alike, so both
 * price identically. Exact decimal arithmetic only.
 */
final class SalesLinePricer
{
    public const SCALE = 4;

    public function __construct(private readonly PriceResolver $prices) {}

    /**
     * @param  array<string, mixed>  $line  product_id (public), quantity, optional unit_price + override_reason
     * @return array{product: Product, quantity: BigDecimal, attributes: array<string, mixed>, override_by: int|null}
     */
    public function price(OrganizationMember $actor, int $organizationId, SalesChannel $channel, PaymentTerms $terms, CarbonInterface $date, array $line, string $field): array
    {
        $product = Product::query()->with('unit')->where('organization_id', $organizationId)->where('ulid', (string) ($line['product_id'] ?? ''))->first();
        if ($product === null) {
            throw new BusinessRuleViolation('The product does not exist.', 'PRODUCT_NOT_FOUND', ["{$field}.product_id" => ['Unknown product.']]);
        }
        if (! $product->is_active) {
            throw new BusinessRuleViolation("{$product->part_number} is inactive.", 'MASTER_DATA_INACTIVE', ["{$field}.product_id" => ['Inactive product.']]);
        }
        $quantity = $this->quantity((string) $line['quantity'], $product, "{$field}.quantity");

        $type = $channel->priceType($terms);
        $list = $this->prices->current($product, $type, $date);
        if ($list === null) {
            throw new BusinessRuleViolation("{$product->part_number} has no {$type->label()} yet.", 'PRICE_NOT_SET', ["{$field}.product_id" => ["No {$type->label()} is set."]]);
        }
        $listAmount = $list->getAmount()->toScale(self::SCALE);
        $unit = $listAmount;
        $overrideReason = null;
        $overrideBy = null;
        $requested = $line['unit_price'] ?? null;
        if ($requested !== null && $requested !== '' && ! BigDecimal::of($requested)->isEqualTo($listAmount)) {
            if (! $actor->can(P::ORDERS_OVERRIDE_PRICE)) {
                throw new BusinessRuleViolation('You may not change the list price.', 'PRICE_OVERRIDE_FORBIDDEN', ["{$field}.unit_price" => ['Price override is not permitted.']], 403);
            }
            $overrideReason = trim((string) ($line['override_reason'] ?? ''));
            if ($overrideReason === '') {
                throw new BusinessRuleViolation('A reason is required to change the price.', 'OVERRIDE_REASON_REQUIRED', ["{$field}.override_reason" => ['Enter a reason.']]);
            }
            $unit = BigDecimal::of($requested)->toScale(self::SCALE, RoundingMode::Unnecessary);
            $overrideBy = (int) $actor->getAuthIdentifier();
        }

        return [
            'product' => $product,
            'quantity' => $quantity,
            'override_by' => $overrideBy,
            'attributes' => [
                'part_number' => $product->part_number,
                'description' => mb_substr((string) $product->description, 0, 500),
                'unit_code' => $product->unit->code,
                'price_type' => $type->value,
                'list_price' => (string) $listAmount,
                'unit_price' => (string) $unit,
                'override_reason' => $overrideReason,
                'quantity_requested' => (string) $quantity->toScale(self::SCALE),
                'line_total' => (string) self::lineTotal($quantity, $unit),
            ],
        ];
    }

    public function quantity(string $value, Product $product, string $field, bool $allowZero = false): BigDecimal
    {
        $quantity = BigDecimal::of($value);
        if ($quantity->isNegative() || (! $allowZero && $quantity->isZero())) {
            throw new BusinessRuleViolation('The quantity must be greater than zero.', 'QUANTITY_INVALID', [$field => ['Enter a quantity above zero.']]);
        }
        $product->loadMissing('unit');
        if (! $product->unit->allows_decimal && ! $quantity->toScale(0, RoundingMode::Down)->isEqualTo($quantity)) {
            throw new BusinessRuleViolation("{$product->part_number} is sold in whole {$product->unit->code}.", 'QUANTITY_INVALID', [$field => ['Whole numbers only.']]);
        }

        return $quantity;
    }

    public static function lineTotal(BigDecimal $quantity, BigDecimal|string $unitPrice): BigDecimal
    {
        return $quantity->multipliedBy($unitPrice)->toScale(self::SCALE, RoundingMode::HalfUp);
    }
}
