<?php

namespace App\Modules\Inventory\Data;

use App\Modules\Inventory\Enums\MovementType;
use Brick\Math\BigDecimal;

/**
 * One movement to post. Costing:
 *  - inbound with $totalValue: exactly that value (reversal of an outbound);
 *  - inbound with $useAverageCost and stock in the pool: current average
 *    (adjustment increase, decision B7), otherwise $unitCost;
 *  - inbound otherwise: $unitCost (required);
 *  - outbound with $unitCost: that cost, capped at the pool value (transfer
 *    shortage at dispatch cost);
 *  - outbound otherwise: current average.
 */
final class MovementInstruction
{
    public function __construct(
        public readonly MovementType $type,
        public readonly int $productId,
        public readonly int $warehouseId,
        public readonly ?int $locationId,
        public readonly BigDecimal $quantity,
        public readonly ?BigDecimal $unitCost = null,
        public readonly ?BigDecimal $totalValue = null,
        public readonly bool $useAverageCost = false,
        public readonly ?string $sourceLineUlid = null,
        public readonly ?int $reversesMovementId = null,
        /** Request field the line came from, for error messages (e.g. "lines.2"). */
        public readonly string $field = 'lines',
    ) {}
}
