<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\AccountingPeriodStatus;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class AccountingPeriodTest extends TestCase
{
    public function testPeriodKeepsExplicitCalendarBoundariesAndInitialState(): void
    {
        $weg = new Weg();
        $start = new \DateTimeImmutable('2024-01-01 17:45:00+01:00');
        $end = new \DateTimeImmutable('2024-12-31 22:30:00+01:00');
        $createdAt = new \DateTimeImmutable('2026-10-17T10:00:00+02:00');

        $period = new AccountingPeriod($weg, $start, $end, $createdAt);

        self::assertSame('2024-01-01', $period->getStartDate()->format('Y-m-d'));
        self::assertSame('2024-12-31', $period->getEndDate()->format('Y-m-d'));
        self::assertSame(AccountingPeriodStatus::Open, $period->getStatus());
        self::assertSame(1, $period->getRevision());
        self::assertNull($period->getLockedAt());
        self::assertSame($createdAt, $period->getCreatedAt());
    }

    public function testLeapDayIsAnAllowedExplicitPeriodBoundary(): void
    {
        $period = new AccountingPeriod(new Weg(), new \DateTimeImmutable('2024-02-29'), new \DateTimeImmutable('2024-02-29'));

        self::assertSame('2024-02-29', $period->getStartDate()->format('Y-m-d'));
        self::assertSame('2024-02-29', $period->getEndDate()->format('Y-m-d'));
    }

    public function testReversedPeriodBoundariesAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AccountingPeriod(new Weg(), new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2024-12-31'));
    }

    public function testLifecycleLocksClosedPeriodsAndIncrementsRevision(): void
    {
        $period = new AccountingPeriod(new Weg(), new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $period->changeStatus(AccountingPeriodStatus::Reconciliation, new \DateTimeImmutable('2026-10-17T12:00:00Z'));
        $period->changeStatus(AccountingPeriodStatus::Ready, new \DateTimeImmutable('2026-10-17T12:01:00Z'));
        $closedAt = new \DateTimeImmutable('2026-10-17T12:02:00Z');
        $period->changeStatus(AccountingPeriodStatus::Closed, $closedAt);
        self::assertSame($closedAt, $period->getLockedAt());
        self::assertSame(4, $period->getRevision());
        $this->expectException(\DomainException::class);
        $period->changeStatus(AccountingPeriodStatus::Open, new \DateTimeImmutable());
    }
}
