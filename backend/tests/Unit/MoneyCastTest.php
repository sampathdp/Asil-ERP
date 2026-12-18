<?php

namespace Tests\Unit;

use App\Modules\Shared\Casts\MoneyCast;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MoneyCastTest extends TestCase
{
    private function model(): Model
    {
        return new class extends Model {};
    }

    #[Test]
    public function it_reads_decimal_strings_without_float_conversion(): void
    {
        $money = (new MoneyCast('currency_code'))->get($this->model(), 'total', '1234567890123.4567', ['currency_code' => 'LKR']);

        $this->assertSame('1234567890123.4567', (string) $money->getAmount());
        $this->assertSame('LKR', $money->getCurrency()->getCurrencyCode());
    }

    #[Test]
    public function it_stores_four_decimal_places_and_the_currency(): void
    {
        $money = Money::of('0.1', 'LKR', MoneyCast::context())->plus(Money::of('0.2', 'LKR', MoneyCast::context()));

        $stored = (new MoneyCast('currency_code'))->set($this->model(), 'total', $money, []);

        // 0.1 + 0.2 is exactly 0.3 in decimal arithmetic (0.30000000000000004 in float).
        $this->assertSame(['total' => '0.3000', 'currency_code' => 'LKR'], $stored);
    }

    #[Test]
    public function it_refuses_implicit_currency_conversion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new MoneyCast('currency_code'))->set($this->model(), 'total', Money::of('10', 'USD'), ['currency_code' => 'LKR']);
    }

    #[Test]
    public function it_refuses_floats_and_plain_numbers(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new MoneyCast('currency_code'))->set($this->model(), 'total', 10.5, []);
    }
}
