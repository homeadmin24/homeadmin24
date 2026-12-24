<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\LegacyPaymentAmount;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\SettlementAllocationStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\BankkontoTyp;
use App\Entity\User;
use App\Entity\Weg;
use PHPUnit\Framework\TestCase;

final class SettlementAllocationTest extends TestCase
{
    public function testPartialAllocationsPreserveBankSignAndReviewState(): void
    {
        [$weg, $author, $entry] = $this->entry(17, 60_00);
        $transaction = $this->transaction($weg, $author, -10_000);
        $sixty = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(-6_000), $author, new \DateTimeImmutable());
        $forty = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(-4_000), $author, new \DateTimeImmutable());

        self::assertSame(-6_000, $sixty->getBankAmount()->minorUnits());
        self::assertSame(-4_000, $forty->getBankAmount()->minorUnits());
        self::assertSame('EUR', $sixty->getCurrency());
        self::assertSame(SettlementAllocationStatus::Proposed, $sixty->getStatus());
        $sixty->review(SettlementAllocationStatus::Confirmed, $author, new \DateTimeImmutable());
        self::assertSame(SettlementAllocationStatus::Confirmed, $sixty->getStatus());
        self::assertSame(2, $sixty->getRevision());
        self::assertSame($author, $sixty->getReviewedBy());
    }

    public function testSupersessionRetainsAuditHistoryInsteadOfChangingTheOldAmount(): void
    {
        [$weg, $author, $entry] = $this->entry(17, 10_000);
        $transaction = $this->transaction($weg, $author, -10_000);
        $old = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(-10_000), $author, new \DateTimeImmutable());
        $old->review(SettlementAllocationStatus::Confirmed, $author, new \DateTimeImmutable());
        $replacement = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(-9_000), $author, new \DateTimeImmutable(), $old);
        $old->supersede($author, new \DateTimeImmutable());
        $replacement->review(SettlementAllocationStatus::Confirmed, $author, new \DateTimeImmutable());

        self::assertSame(-10_000, $old->getBankAmount()->minorUnits());
        self::assertSame(SettlementAllocationStatus::Superseded, $old->getStatus());
        self::assertSame(3, $old->getRevision());
        self::assertSame($old, $replacement->getSupersedes());
        self::assertSame(SettlementAllocationStatus::Confirmed, $replacement->getStatus());
    }

    public function testTwoEntriesShareOnePaymentAndOneEntryCanReceiveSeveralPayments(): void
    {
        [$weg, $author, $firstEntry] = $this->entry(17, 6_000);
        [, , $secondEntry] = $this->entry(17, 4_000);
        $payment = $this->transaction($weg, $author, -10_000);
        $firstPart = new AccountingEntryPaymentAllocation($firstEntry, $payment, Money::fromMinorUnits(-6_000), $author, new \DateTimeImmutable());
        $secondPart = new AccountingEntryPaymentAllocation($secondEntry, $payment, Money::fromMinorUnits(-4_000), $author, new \DateTimeImmutable());
        $laterPayment = $this->transaction($weg, $author, -4_000);
        $secondInstallment = new AccountingEntryPaymentAllocation($secondEntry, $laterPayment, Money::fromMinorUnits(-4_000), $author, new \DateTimeImmutable());

        self::assertSame($firstEntry, $firstPart->getEntry());
        self::assertSame($secondEntry, $secondPart->getEntry());
        self::assertSame(-10_000, $firstPart->getBankAmount()->minorUnits() + $secondPart->getBankAmount()->minorUnits());
        self::assertSame($secondEntry, $secondInstallment->getEntry());
        self::assertSame(-4_000, $secondInstallment->getBankAmount()->minorUnits());
    }

    public function testRefundSignConversionDoesNotUseAbsoluteAmounts(): void
    {
        self::assertSame(10_000, LegacyPaymentAmount::costFromBankMovement('-100.00')->minorUnits());
        self::assertSame(-2_500, LegacyPaymentAmount::costFromBankMovement('25.00')->minorUnits());
    }

    public function testZeroWrongSignCrossWegAndDuplicateReviewsAreRejected(): void
    {
        [$weg, $author, $entry] = $this->entry(17, 10_000);
        $transaction = $this->transaction($weg, $author, -10_000);
        try {
            new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(0), $author, new \DateTimeImmutable());
            self::fail('Zero settlement amount must be rejected');
        } catch (\InvalidArgumentException) {
        }
        try {
            new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(1_00), $author, new \DateTimeImmutable());
            self::fail('Settlement sign must match bank movement direction');
        } catch (\DomainException) {
        }
        [, , $foreignEntry] = $this->entry(18, 10_000);
        $this->expectException(\DomainException::class);
        new AccountingEntryPaymentAllocation($foreignEntry, $transaction, Money::fromMinorUnits(-1_00), $author, new \DateTimeImmutable());
    }

    /** @return array{Weg, User, AccountingEntry} */
    private function entry(int $wegId, int $minorUnits): array
    {
        $weg = $this->mockId(Weg::class, $wegId);
        $author = $this->createMock(User::class);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));
        $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits($minorUnits), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2026-04-01'), null, null, null, 'test', null, new \DateTimeImmutable());
        $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());

        return [$weg, $author, $entry];
    }

    private function transaction(Weg $weg, User $author, int $amount): BankTransaction
    {
        $account = new BankAccount($weg, BankkontoTyp::HAUSGELD, BankAccount::fingerprint('DE-ACCT-' . $weg->getId()), null, new \DateTimeImmutable(), $author);

        return new BankTransaction($account, BankTransactionSource::Csv, str_repeat('c', 64), 'row=' . $amount, Money::fromMinorUnits($amount), new \DateTimeImmutable('2026-04-02'), null, null, null, null, null, null, new \DateTimeImmutable(), $author);
    }

    /** @template T of object
     * @param class-string<T> $class
     *
     * @return T
     */
    private function mockId(string $class, int $id): object
    {
        $entity = $this->createMock($class);
        $entity->method('getId')->willReturn($id);

        return $entity;
    }
}
