<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Days;
use App\Support\Money;
use App\Support\NumberToWords;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    public function testMoneyParsingIsExact(): void
    {
        $this->assertSame(4000000, Money::toMinor('40000.00'));
        $this->assertSame(4000000, Money::toMinor('40,000'));
        $this->assertSame(10, Money::toMinor('0.1'));
        $this->assertSame(-307692, Money::toMinor('-3076.92'));
        $this->assertSame('36923.08', Money::fromMinor(3692308));
        $this->assertSame('-0.05', Money::fromMinor(-5));
    }

    public function testDivRoundHalfAwayFromZero(): void
    {
        $this->assertSame(3, Money::divRound(5, 2));
        $this->assertSame(-3, Money::divRound(-5, 2));
        $this->assertSame(2, Money::divRound(9, 4));
    }

    public function testHalfDays(): void
    {
        $this->assertSame(3, Days::toHalves('1.5'));
        $this->assertSame(4, Days::toHalves('2.0'));
        $this->assertSame('0.5', Days::fromHalves(1));
        $this->assertSame('26.0', Days::fromHalves(52));
        $this->assertSame('1.5', Days::format('1.5'));
        $this->assertSame('2', Days::format('2.0'));
        $this->expectException(\InvalidArgumentException::class);
        Days::toHalves('0.3');
    }

    public function testAmountInWords(): void
    {
        $this->assertSame(
            'Thirty-Six Thousand Nine Hundred Twenty-Three Rupees and Eight Paisa Only',
            NumberToWords::amount(3692308)
        );
        $this->assertSame('One Lakh Twenty-Five Thousand Rupees Only', NumberToWords::amount(12500000));
        $this->assertSame('One Hundred Twenty-Five Thousand Rupees Only', NumberToWords::amount(12500000, 'Rupees', 'Paisa', 'international'));
        $this->assertSame('Zero Rupees Only', NumberToWords::amount(0));
    }
}
