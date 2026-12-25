<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Hga;

use App\Accounting\Hga\ExactCents;
use App\Accounting\Value\Money;
use App\Accounting\Value\Ratio;
use PHPUnit\Framework\TestCase;

final class ExactCentsTest extends TestCase
{
    public function testThreeThirdsAddUpWithoutLosingACent(): void
    {
        $third = ExactCents::fromMinorUnits(1000)->times(Ratio::fromIntegers(1, 3));

        self::assertSame(333, $third->round()->minorUnits());
        self::assertSame(1000, $third->plus($third)->plus($third)->round()->minorUnits());
    }

    public function testHalfCentsRoundAwayFromZeroInBothDirections(): void
    {
        $ratio = Ratio::fromIntegers(290, 1000);

        self::assertSame(44, ExactCents::fromMinorUnits(150)->times($ratio)->round()->minorUnits());
        self::assertSame(-44, ExactCents::fromMinorUnits(-150)->times($ratio)->round()->minorUnits());
        self::assertSame(0, ExactCents::fromMinorUnits(1)->times(Ratio::fromIntegers(499, 1000))->round()->minorUnits());
    }

    public function testOverflowIsReportedInsteadOfBecomingAFloat(): void
    {
        $this->expectException(\OverflowException::class);
        ExactCents::fromMinorUnits(Money::MAX_MINOR_UNITS)->times(Ratio::fromIntegers(99, 100));
    }
}
