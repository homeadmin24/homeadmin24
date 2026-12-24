<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\AmbiguousLegacyAccountingPeriod;
use App\Accounting\Exception\LegacyAccountingPeriodNotFound;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;
use App\Repository\Accounting\AccountingPeriodRepository;

/** Resolves legacy calendar years only to an explicitly matching Jan 1–Dec 31 period. */
final readonly class LegacyYearAccountingPeriodResolver
{
    public function __construct(private AccountingPeriodRepository $periods)
    {
    }

    public function resolve(Weg $weg, int $year): AccountingPeriod
    {
        if ($year < 1 || $year > 9999) {
            throw new \InvalidArgumentException('Legacy accounting year must be between 1 and 9999.');
        }
        $matches = $this->periods->findBy([
            'weg' => $weg,
            'startDate' => new \DateTimeImmutable(\sprintf('%04d-01-01', $year)),
            'endDate' => new \DateTimeImmutable(\sprintf('%04d-12-31', $year)),
        ]);

        return self::resolveCandidates($year, $matches);
    }

    /** @param list<AccountingPeriod> $matches */
    public static function resolveCandidates(int $year, array $matches): AccountingPeriod
    {
        $startDate = \sprintf('%04d-01-01', $year);
        $endDate = \sprintf('%04d-12-31', $year);
        $matches = array_values(array_filter($matches, static fn (AccountingPeriod $period): bool => $startDate === $period->getStartDate()->format('Y-m-d')
            && $endDate === $period->getEndDate()->format('Y-m-d')));
        if ([] === $matches) {
            throw new LegacyAccountingPeriodNotFound(\sprintf('No explicit calendar-year period exists for %d.', $year));
        }
        if (1 !== \count($matches)) {
            throw new AmbiguousLegacyAccountingPeriod(\sprintf('More than one accounting period matches legacy year %d.', $year));
        }

        return $matches[0];
    }
}
