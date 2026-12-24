<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Hga;

use App\Accounting\Hga\CentShare;
use App\Accounting\Value\Money;
use App\Accounting\Value\Ratio;
use PHPUnit\Framework\TestCase;

final class CentShareTest extends TestCase
{
    public function testHalfCentsAndNegativeRefundsRoundSymmetrically(): void
    {
        $calculator = new CentShare();
        self::assertSame(29, $calculator->calculate(Money::fromMinorUnits(150), Ratio::fromIntegers(190, 1000))->minorUnits());
        self::assertSame(-29, $calculator->calculate(Money::fromMinorUnits(-150), Ratio::fromIntegers(190, 1000))->minorUnits());
        self::assertSame(8132, $calculator->calculate(Money::fromMinorUnits(24395), Ratio::fromIntegers(1, 3))->minorUnits());
        self::assertSame(0, $calculator->calculate(Money::fromMinorUnits(24395), Ratio::fromIntegers(0, 1))->minorUnits());
    }

    public function testLargeValuesNeverSilentlyConvertToFloat(): void
    {
        $this->expectException(\OverflowException::class);
        (new CentShare())->calculate(Money::fromMinorUnits(Money::MAX_MINOR_UNITS), Ratio::fromIntegers(99, 100));
    }
}
