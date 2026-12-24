<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryRevision;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class AccountingEntryTest extends TestCase
{
    public function testEntryAllowsServiceDatesOutsideItsBookingDateAndStartsAsProposed(): void
    {
        $entry = $this->entry(
            new \DateTimeImmutable('2025-02-14'),
            new \DateTimeImmutable('2024-01-01'),
            new \DateTimeImmutable('2024-12-31'),
        );

        self::assertSame('2025-02-14', $entry->getBookingDate()->format('Y-m-d'));
        self::assertSame('2024-01-01', $entry->getServiceStart()?->format('Y-m-d'));
        self::assertSame(ReviewStatus::Proposed, $entry->getReviewStatus());
        self::assertSame('12345.67', $entry->getAmount()->toCanonical());
    }

    public function testPeriodWegMismatchIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->entryFor(new Weg(), $this->period(new Weg()));
    }

    public function testUnknownCategoryAndOutOfRangeConfidenceAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->entry(confidence: 10001);
    }

    public function testUnknownCategoryIsRejectedByTheTypedCategoryContract(): void
    {
        $this->expectException(\ValueError::class);
        AccountingCategory::from('not_a_category');
    }

    public function testClosedPeriodRejectsEntryCreationAndConfirmedCorrectionReturnsToProposed(): void
    {
        $entry = $this->entry();
        $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable('2026-10-19T10:00:00Z'));
        $entry->amend(Money::fromCanonical('12400.00'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-02-14'), null, null, null, 'manual', 9000, new \DateTimeImmutable('2026-10-19T10:01:00Z'));

        self::assertSame(ReviewStatus::Proposed, $entry->getReviewStatus());
        self::assertSame(3, $entry->getRevision());

        $period = $entry->getPeriod();
        $period->changeStatus(AccountingPeriodStatus::Reconciliation, new \DateTimeImmutable());
        $period->changeStatus(AccountingPeriodStatus::Ready, new \DateTimeImmutable());
        $period->changeStatus(AccountingPeriodStatus::Closed, new \DateTimeImmutable());
        $this->expectException(\DomainException::class);
        $entry->amend(Money::fromCanonical('1.00'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-02-14'), null, null, null, 'manual', null, new \DateTimeImmutable());
    }

    public function testClosedPeriodRejectsNewEntries(): void
    {
        $weg = new Weg();
        $period = $this->period($weg);
        $period->changeStatus(AccountingPeriodStatus::Reconciliation, new \DateTimeImmutable());
        $period->changeStatus(AccountingPeriodStatus::Ready, new \DateTimeImmutable());
        $period->changeStatus(AccountingPeriodStatus::Closed, new \DateTimeImmutable());

        $this->expectException(\DomainException::class);
        $this->entryFor($weg, $period);
    }

    public function testRevisionCapturesAnImmutableValueSnapshot(): void
    {
        $entry = $this->entry();
        $author = new User();
        $initial = new AccountingEntryRevision($entry, $author, new \DateTimeImmutable('2026-10-19T10:00:00Z'), 'initial proposal');
        $entry->amend(Money::fromCanonical('12400.00'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-02-14'), null, null, null, 'manual', null, new \DateTimeImmutable('2026-10-19T10:01:00Z'));
        $amended = new AccountingEntryRevision($entry, $author, new \DateTimeImmutable('2026-10-19T10:01:00Z'), 'corrected value');

        self::assertSame(1234567, $initial->getSnapshot()['amount_minor_units']);
        self::assertSame(1, $initial->getRevision());
        self::assertSame(2, $amended->getRevision());
        self::assertSame(ReviewStatus::Proposed->value, $amended->getSnapshot()['review_status']);
    }

    private function entry(?\DateTimeImmutable $booking = null, ?\DateTimeImmutable $serviceStart = null, ?\DateTimeImmutable $serviceEnd = null, ?int $confidence = 9000): AccountingEntry
    {
        $weg = new Weg();

        return $this->entryFor($weg, $this->period($weg), $booking, $serviceStart, $serviceEnd, $confidence);
    }

    private function entryFor(Weg $weg, AccountingPeriod $period, ?\DateTimeImmutable $booking = null, ?\DateTimeImmutable $serviceStart = null, ?\DateTimeImmutable $serviceEnd = null, ?int $confidence = 9000): AccountingEntry
    {
        return new AccountingEntry($weg, $period, Money::fromCanonical('12345.67'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, $booking ?? new \DateTimeImmutable('2025-02-14'), $serviceStart, $serviceEnd, null, 'manual', $confidence, new \DateTimeImmutable('2026-10-19T09:00:00Z'));
    }

    private function period(Weg $weg): AccountingPeriod
    {
        return new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
    }
}
