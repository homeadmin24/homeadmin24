<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Value\Ratio;
use App\Entity\WegEinheit;
use App\Service\Hga\Calculation\DistributionService;

/** Reads the share of a unit for a distribution key as an exact ratio. */
final readonly class HgaDistributionRatio
{
    public function __construct(private DistributionService $distribution)
    {
    }

    public function forUnit(WegEinheit $unit, string $key, int $unitCount): Ratio
    {
        $value = match ($key) {
            '02*' => $this->distribution->getDistributionShare($unit, $key) ?? '0/1',
            '03*' => '1/' . $unitCount,
            '04*' => '0/1',
            '05*' => $unit->getMiteigentumsanteile(),
            '06*' => $unit->getHebeanlage() ?: '0/1',
            default => throw new \DomainException('Unsupported distribution key.'),
        };
        if (!\is_string($value) || !preg_match('/^(\d+)(?:\/(\d+))?$/D', $value, $parts)) {
            throw new \DomainException('An exact rational distribution basis is required.');
        }

        return Ratio::fromIntegers((int) $parts[1], isset($parts[2]) ? (int) $parts[2] : ('05*' === $key ? 1000 : 1));
    }
}
