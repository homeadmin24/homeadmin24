<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Exception\SettlementAllocationConflict;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\BankkontoTyp;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\Accounting\AccountingEntryPaymentAllocationRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\SettlementAllocationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class SettlementAllocationServiceTest extends TestCase
{
    public function testConfirmedAllocationsCanReachButNeverExceedTheBankAmount(): void
    {
        [$service, $actor, $entry, $transaction, $entityManager, $connection, $repository] = $this->fixture([0, -6_000, -10_000]);
        $first = $this->allocation($entry, $transaction, $actor, -6_000, 71);
        $second = $this->allocation($entry, $transaction, $actor, -4_000, 72);
        $overflow = $this->allocation($entry, $transaction, $actor, -1, 73);
        $repository->expects(self::exactly(3))->method('confirmedBankAmountMinorUnits')->with($transaction)->willReturnOnConsecutiveCalls(0, -6_000, -10_000);
        $entityManager->expects(self::exactly(24))->method('lock');
        $entityManager->expects(self::exactly(2))->method('flush');
        $connection->expects(self::exactly(4))->method('beginTransaction');
        $connection->expects(self::exactly(3))->method('commit');
        $connection->expects(self::once())->method('isTransactionActive')->willReturn(true);
        $connection->expects(self::once())->method('rollBack');

        self::assertSame($first, $service->confirm($first));
        self::assertSame($first, $service->confirm($first), 'A retry must not count the same confirmation twice.');
        self::assertSame($second, $service->confirm($second));
        self::assertSame(ReviewStatus::Confirmed, $entry->getReviewStatus());
        self::assertSame('confirmed', $first->getStatus()->value);
        self::assertSame('confirmed', $second->getStatus()->value);
        try {
            $service->confirm($overflow);
            self::fail('Over-allocation must be rejected');
        } catch (SettlementAllocationConflict) {
            self::assertSame('proposed', $overflow->getStatus()->value);
        }
    }

    public function testSupersedingAllocationReplacesPriorConfirmedAmountAtomically(): void
    {
        [$service, $actor, $entry, $transaction, $entityManager, $connection, $repository] = $this->fixture([-10_000]);
        $old = $this->allocation($entry, $transaction, $actor, -10_000, 81);
        $old->review(\App\Accounting\Value\SettlementAllocationStatus::Confirmed, $actor, new \DateTimeImmutable());
        $replacement = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits(-9_000), $actor, new \DateTimeImmutable(), $old);
        $this->setId($replacement, 82);
        $repository->expects(self::once())->method('confirmedBankAmountMinorUnits')->with($transaction)->willReturn(-10_000);
        $entityManager->expects(self::exactly(7))->method('lock');
        $entityManager->expects(self::once())->method('flush');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');

        $service->confirm($replacement);

        self::assertSame('superseded', $old->getStatus()->value);
        self::assertSame('confirmed', $replacement->getStatus()->value);
        self::assertSame(-10_000, $old->getBankAmount()->minorUnits());
        self::assertSame(3, $old->getRevision());
    }

    /**
     * @param list<int> $currentSums
     *
     * @return array{SettlementAllocationService, User, AccountingEntry, BankTransaction, MockObject&EntityManagerInterface, MockObject&Connection, MockObject&AccountingEntryPaymentAllocationRepository}
     */
    private function fixture(array $currentSums): array
    {
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(31);
        $actor = $this->createMock(User::class);
        $actor->method('getId')->willReturn(41);
        $actor->method('isActive')->willReturn(true);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));
        $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits(10_000), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2026-04-01'), null, null, null, 'test', null, new \DateTimeImmutable());
        $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        $this->setId($entry, 51);
        $account = new BankAccount($weg, BankkontoTyp::HAUSGELD, BankAccount::fingerprint('DE-SETTLEMENT'), null, new \DateTimeImmutable(), $actor);
        $this->setId($account, 52);
        $transaction = new BankTransaction($account, BankTransactionSource::Csv, str_repeat('d', 64), 'row=100', Money::fromMinorUnits(-10_000), new \DateTimeImmutable('2026-04-02'), null, null, null, null, null, null, new \DateTimeImmutable(), $actor);
        $this->setId($transaction, 53);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($actor);
        $membership = new WegMembershipRecord($actor, $weg, [WegMembershipRole::Accountant]);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->with($actor, $weg)->willReturn($membership);
        $wegAccess = new WegMembershipAccess($security, $memberships);
        $repository = $this->createMock(AccountingEntryPaymentAllocationRepository::class);
        $repository->method('confirmedBankAmountMinorUnits')->willReturnOnConsecutiveCalls(...$currentSums);
        $connection = $this->createMock(Connection::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $service = new SettlementAllocationService($entityManager, $security, $wegAccess, $repository);

        return [$service, $actor, $entry, $transaction, $entityManager, $connection, $repository];
    }

    private function allocation(AccountingEntry $entry, BankTransaction $transaction, User $actor, int $amount, int $id): AccountingEntryPaymentAllocation
    {
        $allocation = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits($amount), $actor, new \DateTimeImmutable());
        $this->setId($allocation, $id);

        return $allocation;
    }

    private function setId(object $entity, int $id): void
    {
        $property = new \ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }
}
