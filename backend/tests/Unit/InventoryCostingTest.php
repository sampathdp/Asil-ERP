<?php

namespace Tests\Unit;

use App\Modules\Inventory\Enums\MovementType;
use App\Modules\Inventory\Enums\StockAdjustmentStatus;
use App\Modules\Inventory\Enums\StockTransferStatus;
use App\Modules\Inventory\Services\CostCalculator;
use App\Modules\Warehouses\Enums\OpeningStockStatus;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class InventoryCostingTest extends TestCase
{
    #[Test]
    public function the_average_cost_is_rounded_half_up_to_four_decimals(): void
    {
        $this->assertSame('33.3333', (string) CostCalculator::average(BigDecimal::of('3'), BigDecimal::of('100')));
        $this->assertSame('0.6667', (string) CostCalculator::average(BigDecimal::of('3'), BigDecimal::of('2')));
        $this->assertNull(CostCalculator::average(BigDecimal::zero(), BigDecimal::zero()));
    }

    #[Test]
    public function outbound_value_is_proportional_and_empties_the_pool_exactly(): void
    {
        // 1 of 3 units worth 100.0000 leaves at 33.3333; the last unit takes the residue.
        $pool = [BigDecimal::of('3'), BigDecimal::of('100')];
        $first = CostCalculator::outboundValue(BigDecimal::of('1'), ...$pool);
        $this->assertSame('33.3333', (string) $first);

        $remaining = [BigDecimal::of('2'), BigDecimal::of('100')->minus($first)];
        $second = CostCalculator::outboundValue(BigDecimal::of('1'), ...$remaining);
        $this->assertSame('33.3334', (string) $second); // 66.6667 / 2 = 33.33335, half up

        $last = [BigDecimal::of('1'), $remaining[1]->minus($second)];
        $this->assertSame('33.3333', (string) CostCalculator::outboundValue(BigDecimal::of('1'), ...$last));
        $this->assertSame('100.0000', (string) $first->plus($second)->plus('33.3333'));
    }

    #[Test]
    public function extension_and_unit_cost_never_use_floats(): void
    {
        // 0.1 + 0.2 style traps stay exact.
        $this->assertSame('0.3000', (string) CostCalculator::extend(BigDecimal::of('3'), BigDecimal::of('0.1')));
        $this->assertSame('3.0002', (string) CostCalculator::extend(BigDecimal::of('0.6667'), BigDecimal::of('4.5'))); // 3.00015
        $this->assertSame('99999999999999.9999', (string) CostCalculator::extend(BigDecimal::of('1'), BigDecimal::of('99999999999999.9999')));
        $this->assertSame('0.0000', (string) CostCalculator::unitCost(BigDecimal::of('10'), BigDecimal::zero()));
        $this->assertSame('3.3333', (string) CostCalculator::unitCost(BigDecimal::of('10'), BigDecimal::of('3')));
    }

    #[Test]
    public function movement_types_declare_their_effects(): void
    {
        $this->assertTrue(MovementType::TransferOut->affectsBalance());
        $this->assertFalse(MovementType::TransferOut->affectsCostPool());
        $this->assertFalse(MovementType::TransferLoss->affectsBalance());
        $this->assertTrue(MovementType::TransferLoss->affectsCostPool());
        $this->assertTrue(MovementType::AdjustmentIn->isInbound());
        $this->assertFalse(MovementType::ReversalOut->isInbound());
    }

    #[Test]
    public function document_workflows_only_move_forward(): void
    {
        $this->assertFalse(OpeningStockStatus::Posted->canTransitionTo(OpeningStockStatus::Draft));
        $this->assertTrue(OpeningStockStatus::Posted->canTransitionTo(OpeningStockStatus::Reversed));
        $this->assertSame([], OpeningStockStatus::Reversed->allowedTransitions());

        $this->assertTrue(StockAdjustmentStatus::Rejected->isEditable());
        $this->assertFalse(StockAdjustmentStatus::Submitted->isEditable());
        $this->assertFalse(StockAdjustmentStatus::Posted->canTransitionTo(StockAdjustmentStatus::Cancelled));

        $this->assertFalse(StockTransferStatus::Dispatched->canTransitionTo(StockTransferStatus::Cancelled));
        $this->assertTrue(StockTransferStatus::PartiallyReceived->isInTransit());
        $this->assertSame([], StockTransferStatus::ClosedShort->allowedTransitions());
    }
}
