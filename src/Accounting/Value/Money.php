<?php

declare(strict_types=1);

namespace App\Accounting\Value;

final readonly class Money implements \JsonSerializable
{
    public const int MAX_MINOR_UNITS = 999999999999999999;

    private function __construct(private int $minorUnits)
    {
    }

    public static function fromMinorUnits(mixed $minorUnits): self
    {
        if (!\is_int($minorUnits)) {
            throw new \InvalidArgumentException('Money requires integer minor units');
        }
        if ($minorUnits > self::MAX_MINOR_UNITS || $minorUnits < -self::MAX_MINOR_UNITS) {
            throw new \OverflowException('Money exceeds the canonical EUR range');
        }

        return new self($minorUnits);
    }

    public static function fromCanonical(mixed $amount): self
    {
        if (!\is_string($amount) || !preg_match('/^-?(?:0|[1-9][0-9]{0,15})\.[0-9]{2}$/D', $amount) || '-0.00' === $amount) {
            throw new \InvalidArgumentException('Expected canonical EUR string with exactly two decimals');
        }
        $negative = str_starts_with($amount, '-');
        $digits = str_replace(['-', '.'], '', $amount);
        $cents = (int) $digits;

        return self::fromMinorUnits($negative ? -$cents : $cents);
    }

    public static function fromGerman(mixed $amount): self
    {
        if (!\is_string($amount) || !preg_match('/^-?(?:0|[1-9][0-9]*|[1-9][0-9]{0,2}(?:\.[0-9]{3})+),[0-9]{2}$/D', $amount)) {
            throw new \InvalidArgumentException('Expected explicit German EUR string with exactly two decimals');
        }

        return self::fromCanonical(str_replace(',', '.', str_replace('.', '', $amount)));
    }

    public function plus(self $other): self
    {
        // Each operand is bounded below 10^18 cents; their sum fits a 64-bit int.
        return self::fromMinorUnits($this->minorUnits + $other->minorUnits);
    }

    public function minus(self $other): self
    {
        return self::fromMinorUnits($this->minorUnits - $other->minorUnits);
    }

    public function negated(): self
    {
        return self::fromMinorUnits(-$this->minorUnits);
    }

    public function minorUnits(): int
    {
        return $this->minorUnits;
    }

    public function toCanonical(): string
    {
        $absolute = abs($this->minorUnits);

        return ($this->minorUnits < 0 ? '-' : '') . intdiv($absolute, 100) . '.' . mb_str_pad((string) ($absolute % 100), 2, '0', \STR_PAD_LEFT);
    }

    /** @return array{amount: string, currency: string} */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->toCanonical(), 'currency' => 'EUR'];
    }
}
