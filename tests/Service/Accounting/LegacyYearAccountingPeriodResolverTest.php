<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Exception\AmbiguousLegacyAccountingPeriod;
use App\Accounting\Exception\LegacyAccountingPeriodNotFound;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;
use App\Service\Accounting\LegacyYearAccountingPeriodResolver;
use PHPUnit\Framework\TestCase;

final class LegacyYearAccountingPeriodResolverTest extends TestCase
{
    public function testLegacy30DecemberCutoffDoesNotMatchCalendarPeriodEnd(): void
    {
        $periodEndingOnLegacyCutoff = new AccountingPeriod(new Weg(), new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-30'));
        $this->expectException(LegacyAccountingPeriodNotFound::class);
        LegacyYearAccountingPeriodResolver::resolveCandidates(2024, [$periodEndingOnLegacyCutoff]);
    }

    public function testExplicit31DecemberPeriodMatchesAndAmbiguityIsRejected(): void
    {
        $period = new AccountingPeriod(new Weg(), new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        self::assertSame($period, LegacyYearAccountingPeriodResolver::resolveCandidates(2024, [$period]));

        $this->expectException(AmbiguousLegacyAccountingPeriod::class);
        LegacyYearAccountingPeriodResolver::resolveCandidates(2024, [$period, $period]);
    }
}
