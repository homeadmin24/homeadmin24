<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\EvidenceSourceType;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\Accounting\AccountingEntryEvidenceRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingEntryEvidenceService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class AccountingEntryEvidenceServiceTest extends TestCase
{
    public function testPersistedWriteMemberCanRecordEvidenceWithUnknownConfidence(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(7);
        $user->method('isActive')->willReturn(true);
        $weg = $this->createMock(Weg::class);
        $weg->method('getId')->willReturn(11);
        $entry = $this->entry($weg);
        $version = $this->createMock(DocumentVersion::class);
        $version->method('getId')->willReturn(5);
        $version->method('getWeg')->willReturn($weg);
        $version->method('getSha256')->willReturn(str_repeat('a', 64));
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $membership = new WegMembershipRecord($user, $weg, [WegMembershipRole::Accountant]);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->with($user, $weg)->willReturn($membership);
        $access = new WegMembershipAccess($security, $memberships);

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->expects(self::exactly(3))->method('lock')->with(self::anything(), LockMode::PESSIMISTIC_WRITE);
        $entityManager->expects(self::exactly(2))->method('refresh');
        $persisted = [];
        $entityManager->expects(self::exactly(2))->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $entityManager->expects(self::exactly(2))->method('flush');
        $service = new AccountingEntryEvidenceService($entityManager, $security, $access, $this->createMock(AccountingEntryEvidenceRepository::class));

        $link = $service->record($entry, AccountingEntryField::Amount, EvidenceSourceType::DocumentVersion, $version, 'page=2;bbox=10,20,30,40', '123.45', 'invoice-parser', '2.1', null, str_repeat('a', 64), null);

        self::assertCount(2, $persisted);
        self::assertInstanceOf(AccountingEntryEvidence::class, $persisted[1]);
        self::assertSame(AccountingEntryField::Amount, $link->getField());
        self::assertNull($link->getEvidenceReference()->getConfidenceBasisPoints());
    }

    public function testForeignWegReferenceIsRejectedBeforeDatabaseOrMembershipAccess(): void
    {
        $entryWeg = $this->createMock(Weg::class);
        $entryWeg->method('getId')->willReturn(11);
        $otherWeg = $this->createMock(Weg::class);
        $otherWeg->method('getId')->willReturn(12);
        $entry = $this->entry($entryWeg);
        $reference = $this->createMock(\App\Entity\Accounting\EvidenceReference::class);
        $reference->method('getId')->willReturn(6);
        $reference->method('getWeg')->willReturn($otherWeg);
        $security = $this->createMock(Security::class);
        $membershipRepository = $this->createMock(WegMembershipRecordRepository::class);
        $membershipRepository->expects(self::never())->method('forUserAndWeg');
        $access = new WegMembershipAccess($security, $membershipRepository);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getConnection');
        $service = new AccountingEntryEvidenceService($entityManager, $this->createMock(Security::class), $access, $this->createMock(AccountingEntryEvidenceRepository::class));

        $this->expectException(\DomainException::class);
        $service->attach($entry, $reference, AccountingEntryField::Amount);
    }

    private function entry(Weg $weg): AccountingEntry
    {
        $period = $this->createMock(AccountingPeriod::class);
        $period->method('getWeg')->willReturn($weg);
        $period->method('getStatus')->willReturn(\App\Accounting\Value\AccountingPeriodStatus::Open);
        $entry = $this->createMock(AccountingEntry::class);
        $entry->method('getId')->willReturn(21);
        $entry->method('getWeg')->willReturn($weg);
        $entry->method('getPeriod')->willReturn($period);

        return $entry;
    }
}
