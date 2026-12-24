<?php

declare(strict_types=1);

namespace App\Accounting\Hga;

use App\Accounting\Value\Money;
use App\Accounting\Value\Ratio;

/** Round each displayed share half away from zero, retaining any allocation residual. */
final readonly class CentShare
{
    public function calculate(Money $total, Ratio $ratio): Money
    {
        $amount = $total->minorUnits();
        $numerator = $ratio->numerator();
        $denominator = $ratio->denominator();
        $absolute = abs($amount);
        if (0 !== $numerator && $absolute > intdiv(\PHP_INT_MAX, $numerator)) {
            throw new \OverflowException('Share multiplication exceeds integer range.');
        }
        $product = $absolute * $numerator;
        $share = intdiv($product, $denominator);
        $remainder = $product % $denominator;
        if ($remainder >= intdiv($denominator, 2) + $denominator % 2) {
            ++$share;
        }

        return Money::fromMinorUnits($amount < 0 ? -$share : $share);
    }
}
