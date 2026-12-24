<?php

declare(strict_types=1);

namespace App\Tests\Accounting\Value;

use App\Accounting\Value\Ratio;
use PHPUnit\Framework\TestCase;

final class RatioTest extends TestCase
{
    public function testExactNormalizedRatio(): void
    {
        $this->assertSame(['numerator' => '29', 'denominator' => '100'], Ratio::fromIntegers(290, 1000)->jsonSerialize());
        $this->assertSame(['numerator' => '0', 'denominator' => '1'], Ratio::fromIntegers(0, 1000)->jsonSerialize());
        $this->assertSame(['numerator' => '3', 'denominator' => '2'], Ratio::fromIntegers(6, 4)->jsonSerialize());
    }

    public function testInvalidRatios(): void
    {
        foreach ([[1, 0], [-1, 3], [1, -3], [1.0, 3], [null, 3], ['1', 3]] as [$numerator, $denominator]) {
            try {
                Ratio::fromIntegers($numerator, $denominator);
                $this->fail('Invalid ratio accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
