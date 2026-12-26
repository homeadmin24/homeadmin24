<?php

declare(strict_types=1);

namespace App\Accounting\Hga;

use App\Accounting\Value\Money;
use App\Accounting\Value\Ratio;

/** An exact fraction of a cent, so that shares can be added first and rounded once when they are printed. */
final readonly class ExactCents
{
    private function __construct(private int $numerator, private int $denominator)
    {
    }

    public static function fromMinorUnits(int $minorUnits): self
    {
        return new self(Money::fromMinorUnits($minorUnits)->minorUnits(), 1);
    }

    public function times(Ratio $ratio): self
    {
        return self::reduced(self::product($this->numerator, $ratio->numerator()), self::product($this->denominator, $ratio->denominator()));
    }

    public function plus(self $other): self
    {
        $divisor = self::divisor($this->denominator, $other->denominator);
        $sum = self::product($this->numerator, intdiv($other->denominator, $divisor)) + self::product($other->numerator, intdiv($this->denominator, $divisor));

        return self::reduced($sum, self::product($this->denominator, intdiv($other->denominator, $divisor)));
    }

    /** Rounds half away from zero, like CentShare. */
    public function round(): Money
    {
        $absolute = abs($this->numerator);
        $cents = intdiv($absolute, $this->denominator);
        if ($absolute % $this->denominator >= intdiv($this->denominator, 2) + $this->denominator % 2) {
            ++$cents;
        }

        return Money::fromMinorUnits($this->numerator < 0 ? -$cents : $cents);
    }

    private static function reduced(int $numerator, int $denominator): self
    {
        $divisor = self::divisor(abs($numerator), $denominator);

        return new self(intdiv($numerator, $divisor), intdiv($denominator, $divisor));
    }

    /** Half of the integer range, so that the sum of two products still fits. */
    private static function product(int $left, int $right): int
    {
        if (0 !== $right && abs($left) > intdiv(intdiv(\PHP_INT_MAX, 2), abs($right))) {
            throw new \OverflowException('Exact share exceeds integer range.');
        }

        return $left * $right;
    }

    private static function divisor(int $left, int $right): int
    {
        while (0 !== $right) {
            [$left, $right] = [$right, $left % $right];
        }

        return $left;
    }
}
