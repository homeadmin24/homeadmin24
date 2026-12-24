<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testExactArithmeticAndSerialization(): void
    {
        $this->assertSame('0.30', Money::fromCanonical('0.10')->plus(Money::fromCanonical('0.20'))->toCanonical());
        $this->assertSame('-24.00', Money::fromCanonical('1160.00')->minus(Money::fromCanonical('1184.00'))->toCanonical());
        $this->assertSame('0.00', Money::fromCanonical('-1.00')->plus(Money::fromCanonical('1.00'))->toCanonical());
        $this->assertSame('9999999999999999.99', Money::fromCanonical('9999999999999999.99')->toCanonical());
        $this->assertSame(['amount' => '12.34', 'currency' => 'EUR'], Money::fromCanonical('12.34')->jsonSerialize());
        $this->assertSame('-12.34', Money::fromMinorUnits(-1234)->toCanonical());
    }

    public function testGermanBoundaryIsExplicit(): void
    {
        $this->assertSame('2380.40', Money::fromGerman('2.380,40')->toCanonical());
        $this->assertSame('-2380.40', Money::fromGerman('-2380,40')->toCanonical());
        $this->assertSame('0.00', Money::fromGerman('0,00')->toCanonical());
    }

    public function testRejectsFloatsNullMalformedAndOverflow(): void
    {
        foreach ([null, 1.23, 123, '-0.00', '01.00', '1.2', '1.234', '1,00', '1e2', '1x00', "1.00\n", ' 1.00', '10000000000000000.00'] as $value) {
            try {
                Money::fromCanonical($value);
                $this->fail('Invalid canonical amount accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['1.00', '12.34,00', '1,2', '1,000', '-0,00', '€ 1,00'] as $value) {
            try {
                Money::fromGerman($value);
                $this->fail('Invalid German amount accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\OverflowException::class);
        Money::fromCanonical('9999999999999999.99')->plus(Money::fromCanonical('0.01'));
    }

    public function testNegativeOverflowIsRejected(): void
    {
        $this->expectException(\OverflowException::class);
        Money::fromCanonical('-9999999999999999.99')->minus(Money::fromCanonical('0.01'));
    }

    public function testMinorUnitsRejectFloatEvenAtBoundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::fromMinorUnits(123.0);
    }
}
