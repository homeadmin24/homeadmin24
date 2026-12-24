<?php

declare(strict_types=1);

namespace App\Accounting\Value;

final readonly class Ratio implements \JsonSerializable
{
    private function __construct(private int $numerator, private int $denominator)
    {
    }

    public static function fromIntegers(mixed $numerator, mixed $denominator): self
    {
        if (!\is_int($numerator) || !\is_int($denominator) || $numerator < 0 || $denominator <= 0) {
            throw new \InvalidArgumentException('Ratio requires nonnegative integer numerator and positive integer denominator');
        }
        if ($numerator > Money::MAX_MINOR_UNITS || $denominator > Money::MAX_MINOR_UNITS) {
            throw new \InvalidArgumentException('Ratio exceeds the canonical integer range');
        }
        $a = $numerator;
        $b = $denominator;
        while (0 !== $b) {
            [$a, $b] = [$b, $a % $b];
        }

        return new self(intdiv($numerator, $a), intdiv($denominator, $a));
    }

    public function numerator(): int
    {
        return $this->numerator;
    }

    public function denominator(): int
    {
        return $this->denominator;
    }

    /** @return array{numerator: string, denominator: string} */
    public function jsonSerialize(): array
    {
        return ['numerator' => (string) $this->numerator, 'denominator' => (string) $this->denominator];
    }
}
