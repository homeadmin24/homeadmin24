<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\Money;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryRevision;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingEntryService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class AccountingEntryServiceTest extends TestCase
{
    public function testAmendmentLocksAndRefreshesPeriodAndEntryBeforeAllocatingNextRevision(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('isActive')->willReturn(true);
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        $membership = new \App\Entity\WegMembershipRecord($user, $weg, [WegMembershipRole::Accountant]);
        $membershipRepository = $this->createMock(WegMembershipRecordRepository::class);
        $membershipRepository->method('forUserAndWeg')->with($user, $weg)->willReturn($membership);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $access = new WegMembershipAccess($security, $membershipRepository);

        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $entry = new AccountingEntry($weg, $period, Money::fromCanonical('100.00'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2024-06-01'), null, null, null, 'manual', null, new \DateTimeImmutable('2026-10-19T10:00:00Z'));
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $operations = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::exactly(2))->method('lock')->willReturnCallback(static function (object $target, LockMode $mode) use (&$operations, $period): void {
            self::assertSame(LockMode::PESSIMISTIC_WRITE, $mode);
            $operations[] = $target === $period ? 'lock_period' : 'lock_entry';
        });
        $entityManager->expects(self::exactly(2))->method('refresh')->willReturnCallback(static function (object $target) use (&$operations, $period): void {
            $operations[] = $target === $period ? 'refresh_period' : 'refresh_entry';
        });
        $entityManager->expects(self::once())->method('persist')->with(self::isInstanceOf(AccountingEntryRevision::class));
        $entityManager->expects(self::once())->method('flush');

        $service = new AccountingEntryService($entityManager, $security, $access);
        $revision = $service->amend($entry, Money::fromCanonical('125.00'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2024-06-01'), null, null, null, 'manual', null, 'corrected amount');

        self::assertSame(['lock_period', 'refresh_period', 'lock_entry', 'refresh_entry'], $operations);
        self::assertSame(2, $revision->getRevision());
        self::assertSame('proposed', $entry->getReviewStatus()->value);
    }
}
