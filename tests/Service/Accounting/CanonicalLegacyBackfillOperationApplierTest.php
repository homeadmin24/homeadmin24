<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Repository\Accounting\BankTransactionRepository;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingEntryEvidenceService;
use App\Service\Accounting\CanonicalLegacyBackfillOperationApplier;
use App\Service\Accounting\DocumentVersionService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class CanonicalLegacyBackfillOperationApplierTest extends TestCase
{
    public function testExplicitPaymentMappingReusesExistingEntryWithoutCreatingAnotherEntry(): void
    {
        [$applier, $item, $operation, $manager, $entry] = $this->fixture();
        $persisted = [];
        $manager->expects(self::once())->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });

        $result = $applier->apply($item, $operation, $this->user(10));

        self::assertTrue($result->applied);
        self::assertSame('AccountingEntry', $result->targetEntity);
        self::assertSame($entry->getId(), $result->targetId);
        self::assertCount(1, $persisted);
        self::assertInstanceOf(LegacySourceMapping::class, $persisted[0]);
    }

    public function testChangedPaymentSourceIsRejectedBeforeAnyWrite(): void
    {
        [$applier, $item, $operation, $manager, , $payment] = $this->fixture();
        $manager->expects(self::never())->method('persist');
        $payment->setBetrag('-101.00')->setDatum(new \DateTime('2025-06-01'));

        $result = $applier->apply($item, $operation, $this->user(10));

        self::assertFalse($result->applied);
        self::assertSame('source_changed', $result->reasonCode);
    }

    /** @return array{CanonicalLegacyBackfillOperationApplier, LegacyBackfillBatchItem, array<string, mixed>, EntityManagerInterface&MockObject, AccountingEntry, Zahlung} */
    private function fixture(): array
    {
        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic');
        $this->setId($weg, 7);
        $user = $this->user(10);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits(-10000), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-06-01'), null, null, null, 'legacy_rechnung', null, new \DateTimeImmutable());
        $this->setId($entry, 40);
        $payment = (new Zahlung())->setBetrag('-100.00')->setDatum(new \DateTime('2025-06-01'));
        $this->setId($payment, 30);
        $sourceHash = LegacyBackfillSourceFingerprint::payment($payment, null, null, []);
        $batch = new LegacyBackfillBatch($weg, $period, str_repeat('a', 64), str_repeat('b', 64), $user, new \DateTimeImmutable());
        $item = new LegacyBackfillBatchItem($batch, 'payment', 30, $sourceHash, str_repeat('c', 64), new \DateTimeImmutable());
        $operation = ['source_sha256' => $sourceHash, 'target_entry_id' => 40, 'expected_target_revision' => 1];

        $manager = $this->entityManagerMock();
        $manager->method('find')->willReturnCallback(static fn (string $class): mixed => match ($class) {
            Zahlung::class => $payment,
            AccountingEntry::class => $entry,
            default => null,
        });
        $manager->method('flush');

        $membership = new WegMembershipRecord($user, $weg, [\App\Accounting\Value\WegMembershipRole::Accountant]);
        $membershipRepository = $this->createMock(WegMembershipRecordRepository::class);
        $membershipRepository->method('forUserAndWeg')->willReturn($membership);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);

        $assignments = $this->createMock(LegacyWegAssignmentRepository::class);
        $assignments->method('forSource')->willReturn(new LegacyWegAssignment(LegacyWegSource::Zahlung, 30, $weg));
        $bankTransactions = $this->createMock(BankTransactionRepository::class);
        $bankTransactions->method('findBy')->willReturn([]);
        $sourceMappings = $this->createMock(LegacySourceMappingRepository::class);
        $sourceMappings->method('forIdentity')->willReturn(null);
        $applier = new CanonicalLegacyBackfillOperationApplier(
            $manager,
            $assignments,
            $bankTransactions,
            $sourceMappings,
            (new \ReflectionClass(DocumentVersionService::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(AccountingEntryEvidenceService::class))->newInstanceWithoutConstructor(),
            new WegMembershipAccess($security, $membershipRepository),
            '/tmp',
        );

        return [$applier, $item, $operation, $manager, $entry, $payment];
    }

    private function user(int $id): User
    {
        $user = (new User())->setEmail('synthetic@example.invalid');
        $this->setId($user, $id);

        return $user;
    }

    private function entityManagerMock(): EntityManagerInterface&MockObject
    {
        return $this->createMock(EntityManagerInterface::class);
    }

    private function setId(object $entity, int $id): void
    {
        $property = new \ReflectionProperty($entity, 'id');
        $property->setValue($entity, $id);
    }
}
