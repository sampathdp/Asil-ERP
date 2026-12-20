<?php

namespace Tests\Unit;

use App\Modules\Imports\Services\AllocationEngine;
use Brick\Math\BigDecimal;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AllocationEngineTest extends TestCase
{
    /** @param array<int, string> $basis */
    private function split(string $total, array $basis): array
    {
        return array_map(
            fn (array $row) => (string) $row['amount'],
            AllocationEngine::allocate(BigDecimal::of($total), array_map(fn ($b) => BigDecimal::of($b), $basis)),
        );
    }

    public function test_equal_basis_splits_evenly(): void
    {
        $this->assertSame([1 => '50.0000', 2 => '50.0000'], $this->split('100', [1 => '1', 2 => '1']));
    }

    public function test_leftover_goes_to_lowest_key_on_a_tie(): void
    {
        $this->assertSame([1 => '0.0001', 2 => '0.0000', 3 => '0.0000'], $this->split('0.0001', [1 => '1', 2 => '1', 3 => '1']));
    }

    public function test_leftover_goes_to_largest_fraction(): void
    {
        // 10 over 1:1:1 -> 3.3333 each, one 0.0001 step left; all tie -> key 1.
        $this->assertSame([1 => '3.3334', 2 => '3.3333', 3 => '3.3333'], $this->split('10', [1 => '1', 2 => '1', 3 => '1']));
        // 1.0001 over 2:1 -> exact .66673333.. / .33336666.. ; floors .6667 / .3333; step to the larger fraction (key 2).
        $this->assertSame([1 => '0.6667', 2 => '0.3334'], $this->split('1.0001', [1 => '2', 2 => '1']));
    }

    /** @param array<int, string> $basis */
    #[DataProvider('reconciling')]
    public function test_parts_always_add_up_to_the_total(string $total, array $basis): void
    {
        $sum = BigDecimal::zero();
        foreach ($this->split($total, $basis) as $part) {
            $sum = $sum->plus($part);
        }
        $this->assertTrue($sum->isEqualTo(BigDecimal::of($total)->toScale(4)), "sum {$sum} != {$total}");
    }

    /** @return array<string, array{string, array<int, string>}> */
    public static function reconciling(): array
    {
        return [
            'thirds' => ['100.00', [1 => '1', 2 => '1', 3 => '1']],
            'odd weights' => ['40000', [1 => '100', 2 => '300']],
            'tiny total' => ['0.0003', [1 => '7', 2 => '11', 3 => '13']],
            'many parts' => ['999999.9999', array_combine(range(1, 17), array_map(fn ($i) => (string) ($i * 3 + 1), range(1, 17)))],
            'zero part' => ['50', [1 => '0', 2 => '5', 3 => '7']],
        ];
    }

    public function test_zero_basis_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->split('10', [1 => '0', 2 => '0']);
    }

    public function test_negative_amount_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->split('-1', [1 => '1']);
    }

    public function test_zero_basis_part_receives_nothing(): void
    {
        $this->assertSame('0.0000', $this->split('50', [1 => '0', 2 => '5', 3 => '7'])[1]);
    }
}
