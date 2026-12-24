<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\LegacySourceMappingService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class LegacySourceMappingServiceTest extends TestCase
{
    public function testRepeatedImportReturnsTheExistingMappingForTheSameIdentityAndTarget(): void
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
        $assignment = new LegacyWegAssignment(LegacyWegSource::Zahlung, 99, $weg);
        $assignmentRepository = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignmentRepository->method('forSource')->with(LegacyWegSource::Zahlung, 99)->willReturn($assignment);
        $legacyAccess = new LegacyWegAccess(new WegMembershipAccess($security, $membershipRepository), $assignmentRepository, $this->createMock(WegRepository::class));

        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $entry = new AccountingEntry($weg, $period, Money::fromCanonical('60.00'), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2024-04-01'), null, null, null, 'legacy_payment', null, new \DateTimeImmutable());
        $existing = new LegacySourceMapping(LegacyWegSource::Zahlung, 99, 'version-1', $weg, $entry, LegacyAccountingTargetRole::PaymentOrigin, 'payment', $user, new \DateTimeImmutable());
        $mappings = $this->createMock(LegacySourceMappingRepository::class);
        $mappings->expects(self::once())->method('forIdentity')->with(LegacyWegSource::Zahlung, 99, 'version-1', $weg, LegacyAccountingTargetRole::PaymentOrigin, 'payment')->willReturn($existing);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::exactly(3))->method('lock');
        $entityManager->expects(self::exactly(2))->method('refresh');
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $service = new LegacySourceMappingService($entityManager, $security, $legacyAccess, $mappings);

        self::assertSame($existing, $service->map(LegacyWegSource::Zahlung, 99, 'version-1', $entry, LegacyAccountingTargetRole::PaymentOrigin, 'payment'));
    }
}
