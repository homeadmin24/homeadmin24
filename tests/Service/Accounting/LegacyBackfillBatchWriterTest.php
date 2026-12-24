<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillApplyResult;
use App\Accounting\Backfill\LegacyBackfillOperationApplier;
use App\Accounting\Backfill\LegacyBackfillOperationFingerprint;
use App\Accounting\Value\LegacyBackfillBatchStatus;
use App\Accounting\Value\LegacyBackfillItemStatus;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Repository\Accounting\LegacyBackfillBatchItemRepository;
use App\Repository\Accounting\LegacyBackfillBatchRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\LegacyBackfillBatchWriter;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class LegacyBackfillBatchWriterTest extends TestCase
{
    public function testForeignKeyConflictRollsBackThenResumeCompletesExactlyOnce(): void
    {
        [$manager, $writer, $batch, $operations, $applier] = $this->fixture();
        $batch->interrupt(new \DateTimeImmutable());
        $manager->flush();
        $call = 0;
        $applier->expects(self::exactly(2))->method('apply')->willReturnCallback(static function () use (&$call, $manager): LegacyBackfillApplyResult {
            if (0 === $call++) {
                $manager->getConnection()->executeStatement("INSERT INTO legacy_backfill_batch_item (batch_id, source_type, source_id, source_sha256, operation_sha256, status, attempts, created_at) VALUES (999999, 'invoice', 99, '" . str_repeat('a', 64) . "', '" . str_repeat('b', 64) . "', 'pending', 0, CURRENT_TIMESTAMP)");
            }

            return LegacyBackfillApplyResult::applied('AccountingEntry', 42);
        });

        try {
            $writer->processNext($batch, $operations, 1);
            self::fail('The synthetic application failure must escape the transaction.');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException $exception) {
            self::assertStringContainsString('FOREIGN KEY', mb_strtoupper($exception->getMessage()));
        }

        $reloaded = $manager->find(LegacyBackfillBatch::class, $batch->getId());
        self::assertInstanceOf(LegacyBackfillBatch::class, $reloaded);
        self::assertSame(LegacyBackfillBatchStatus::Interrupted, $reloaded->getStatus());
        $items = new LegacyBackfillBatchItemRepository($this->registry($manager));
        $item = $items->forSource($reloaded, 'invoice', 21);
        self::assertInstanceOf(LegacyBackfillBatchItem::class, $item);
        self::assertSame(LegacyBackfillItemStatus::Pending, $item->getStatus());

        $result = $writer->processNext($reloaded, $operations, 1);
        self::assertSame(['applied' => 1, 'rejected' => 0, 'remaining' => 0, 'batch_status' => 'completed'], $result);
        self::assertSame(LegacyBackfillItemStatus::Applied, $item->getStatus());
        self::assertSame(1, $item->getAttempts());
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_backfill_batch_item'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_backfill_batch'));
    }

    public function testChangedApprovedFieldsAreRejectedWithoutCallingApplier(): void
    {
        [$manager, $writer, $batch, $operations, $applier] = $this->fixture();
        $applier->expects(self::never())->method('apply');
        $changed = $operations['invoice:21'];
        $changed['entry'] = ['amount_minor_units' => 12000];

        $result = $writer->processNext($batch, ['invoice:21' => $changed], 1);

        self::assertSame(0, $result['applied']);
        self::assertSame(1, $result['rejected']);
        self::assertSame(0, $result['remaining']);
        $items = new LegacyBackfillBatchItemRepository($this->registry($manager));
        $item = $items->forSource($batch, 'invoice', 21);
        self::assertInstanceOf(LegacyBackfillBatchItem::class, $item);
        self::assertSame(LegacyBackfillItemStatus::Rejected, $item->getStatus());
        self::assertSame('approved_operation_changed', $item->getReasonCode());
    }

    /** @return array{EntityManager, LegacyBackfillBatchWriter, LegacyBackfillBatch, array<string, array<string, mixed>>, LegacyBackfillOperationApplier&\PHPUnit\Framework\MockObject\MockObject} */
    private function fixture(): array
    {
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $manager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        (new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), [Weg::class, User::class, WegMembershipRecord::class, AccountingPeriod::class, LegacyBackfillBatch::class, LegacyBackfillBatchItem::class]));
        $registry = $this->registry($manager);
        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $user = (new User())->setEmail('backfill@example.invalid')->setPassword('synthetic-hash');
        $manager->persist($weg);
        $manager->persist($user);
        $manager->flush();
        $manager->persist(new WegMembershipRecord($user, $weg, [WegMembershipRole::Accountant]));
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $manager->persist($period);
        $manager->flush();

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $access = new WegMembershipAccess($security, new WegMembershipRecordRepository($registry));
        $applier = $this->createMock(LegacyBackfillOperationApplier::class);
        $writer = new LegacyBackfillBatchWriter(
            $manager,
            $security,
            $access,
            new LegacyBackfillBatchRepository($registry),
            new LegacyBackfillBatchItemRepository($registry),
            $applier,
        );
        $sourceHash = str_repeat('a', 64);
        $operation = ['source_sha256' => $sourceHash, 'entry' => ['amount_minor_units' => 10000]];
        $operation['operation_sha256'] = LegacyBackfillOperationFingerprint::hash($operation);
        $batch = $writer->prepare($weg, $period, str_repeat('b', 64), str_repeat('c', 64), [[
            'source_type' => 'invoice',
            'source_id' => 21,
            'source_sha256' => $sourceHash,
            'operation_sha256' => $operation['operation_sha256'],
        ]]);

        return [$manager, $writer, $batch, ['invoice:21' => $operation], $applier];
    }

    private function registry(EntityManager $manager): ManagerRegistry
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return $registry;
    }
}
