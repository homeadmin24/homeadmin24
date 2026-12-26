<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillOperationFingerprint;
use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Comparison\LegacyCanonicalSourceComparator;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingEntryRevision;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Accounting\EvidenceReference;
use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\Accounting\AccountingEntryEvidenceRepository;
use App\Repository\Accounting\BankTransactionRepository;
use App\Repository\Accounting\DocumentVersionRepository;
use App\Repository\Accounting\LegacyBackfillBatchItemRepository;
use App\Repository\Accounting\LegacyBackfillBatchRepository;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingEntryEvidenceService;
use App\Service\Accounting\CanonicalLegacyBackfillOperationApplier;
use App\Service\Accounting\DocumentVersionService;
use App\Service\Accounting\DocumentVersionStorage;
use App\Service\Accounting\LegacyBackfillBatchWriter;
use App\Service\DocumentStoragePath;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class CanonicalLegacyBackfillReplayTest extends TestCase
{
    public function testLinkedInvoicePaymentMapsToSameEntryAndKeepsLegacyRowsUnchanged(): void
    {
        [$manager, $writer, $batch, $operations, $entryId, $paymentId, $invoiceId] = $this->fixture();
        $beforeEntryCount = (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry');
        $beforeEntryTotal = (int) $manager->getConnection()->fetchOne('SELECT SUM(amount_minor_units) FROM accounting_entry');
        $beforePayment = $manager->getConnection()->fetchAssociative('SELECT betrag, datum FROM zahlung WHERE id = ?', [$paymentId]);
        $beforeInvoice = $manager->getConnection()->fetchAssociative('SELECT betrag_mit_steuern, datum_leistung FROM rechnung WHERE id = ?', [$invoiceId]);

        $result = $writer->processNext($batch, $operations, 1);
        $repeat = $writer->processNext($batch, $operations, 1);

        self::assertSame(1, $result['applied'], json_encode($result) . ':' . $manager->getConnection()->fetchOne('SELECT reason_code FROM legacy_backfill_batch_item'));
        self::assertSame(0, $result['remaining']);
        self::assertSame('completed', $repeat['batch_status']);
        self::assertSame($beforeEntryCount, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry'));
        self::assertSame($beforeEntryTotal, (int) $manager->getConnection()->fetchOne('SELECT SUM(amount_minor_units) FROM accounting_entry'));
        self::assertSame($beforePayment, $manager->getConnection()->fetchAssociative('SELECT betrag, datum FROM zahlung WHERE id = ?', [$paymentId]));
        self::assertSame($beforeInvoice, $manager->getConnection()->fetchAssociative('SELECT betrag_mit_steuern, datum_leistung FROM rechnung WHERE id = ?', [$invoiceId]));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_source_mapping'));
        self::assertSame($entryId, (int) $manager->getConnection()->fetchOne('SELECT accounting_entry_id FROM legacy_source_mapping'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_backfill_batch_item WHERE status = ?', ['applied']));
        $preview = ['weg_id' => $batch->getWeg()->getId(), 'period_id' => $batch->getPeriod()->getId(), 'rows' => [
            ['decision' => 'accepted', 'source_type' => 'payment', 'source_id' => $paymentId, 'source_sha256' => $operations['payment:' . $paymentId]['source_sha256']],
        ]];
        self::assertSame(
            ['checked' => 1, 'matched' => 1, 'differences' => []],
            (new LegacyCanonicalSourceComparator())->compare($batch->getPeriod(), $preview, (new LegacySourceMappingRepository($this->registry($manager)))->findBy(['weg' => $batch->getWeg()])),
        );
    }

    public function testExplicitInvoiceOperationCreatesProposedEntryAndPositionLink(): void
    {
        [$manager, $writer, $batch, $operations, , , $invoiceId] = $this->fixture('invoice');
        $sourceBefore = $manager->getConnection()->fetchAssociative('SELECT betrag_mit_steuern, datum_leistung FROM rechnung WHERE id = ?', [$invoiceId]);

        $result = $writer->processNext($batch, $operations, 1);

        self::assertSame(1, $result['applied'], json_encode($result) . ':' . $manager->getConnection()->fetchOne('SELECT reason_code FROM legacy_backfill_batch_item'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry'));
        self::assertSame(10000, (int) $manager->getConnection()->fetchOne('SELECT amount_minor_units FROM accounting_entry'));
        self::assertSame('proposed', $manager->getConnection()->fetchOne('SELECT review_status FROM accounting_entry'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry_revision'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry_invoice_link'));
        self::assertSame($sourceBefore, $manager->getConnection()->fetchAssociative('SELECT betrag_mit_steuern, datum_leistung FROM rechnung WHERE id = ?', [$invoiceId]));
    }

    public function testExplicitPaymentCostMappingUsesReviewedSignBasis(): void
    {
        [$manager, $writer, $batch, $operations, , $paymentId] = $this->fixture('payment_new');
        $sourceBefore = $manager->getConnection()->fetchAssociative('SELECT betrag, datum FROM zahlung WHERE id = ?', [$paymentId]);

        $result = $writer->processNext($batch, $operations, 1);

        self::assertSame(1, $result['applied'], json_encode($result) . ':' . $manager->getConnection()->fetchOne('SELECT reason_code FROM legacy_backfill_batch_item'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry'));
        self::assertSame(10000, (int) $manager->getConnection()->fetchOne('SELECT amount_minor_units FROM accounting_entry'));
        self::assertSame('proposed', $manager->getConnection()->fetchOne('SELECT review_status FROM accounting_entry'));
        self::assertSame($sourceBefore, $manager->getConnection()->fetchAssociative('SELECT betrag, datum FROM zahlung WHERE id = ?', [$paymentId]));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry_revision'));
        self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_source_mapping'));
    }

    public function testExplicitDocumentOperationPreservesFileAndRecordsNoUnreviewedExtraction(): void
    {
        [$manager, $writer, $batch, $operations, , , , $projectDir, $documentId] = $this->fixture('document');
        try {
            $sourceBefore = $manager->getConnection()->fetchAssociative('SELECT dateiname, dateipfad FROM dokument WHERE id = ?', [$documentId]);
            $result = $writer->processNext($batch, $operations, 1);

            self::assertSame(1, $result['applied']);
            self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM document_version'));
            self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM evidence_reference'));
            self::assertSame(1, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_entry_evidence'));
            $evidence = $manager->getConnection()->fetchAssociative('SELECT extracted_value, absence_reason, source_sha256 FROM evidence_reference');
            self::assertNull($evidence['extracted_value']);
            self::assertSame('Legacy document preserved; no value extraction was reviewed.', $evidence['absence_reason']);
            $version = $manager->getConnection()->fetchAssociative('SELECT storage_key, sha256 FROM document_version');
            $storedPath = (new DocumentVersionStorage($projectDir))->file($version['storage_key'], $version['sha256']);
            self::assertSame($evidence['source_sha256'], hash_file('sha256', $storedPath));
            self::assertSame($sourceBefore, $manager->getConnection()->fetchAssociative('SELECT dateiname, dateipfad FROM dokument WHERE id = ?', [$documentId]));
        } finally {
            $this->removeTree($projectDir);
        }
    }

    public function testChangedCanonicalTargetRevisionRejectsPaymentMapping(): void
    {
        [$manager, $writer, $batch, $operations, $entryId] = $this->fixture();
        $entry = $manager->find(AccountingEntry::class, $entryId);
        self::assertInstanceOf(AccountingEntry::class, $entry);
        $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        $manager->flush();

        $result = $writer->processNext($batch, $operations, 1);

        self::assertSame(0, $result['applied']);
        self::assertSame(1, $result['rejected']);
        self::assertSame('existing_target_revision_changed', $manager->getConnection()->fetchOne('SELECT reason_code FROM legacy_backfill_batch_item'));
        self::assertSame(0, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_source_mapping'));
    }

    public function testShadowSourceComparisonStaysWithinTwoWegsAndTwoYearsWithoutWrites(): void
    {
        [$manager, , $initialBatch] = $this->fixture();
        $wegOne = $initialBatch->getWeg();
        $periodOne2025 = $initialBatch->getPeriod();
        $wegTwo = (new Weg())->setBezeichnung('Second synthetic WEG')->setAdresse('Second synthetic address');
        $user = (new User())->setEmail('shadow-comparison@example.invalid')->setPassword('synthetic-hash');
        $periodOne2024 = new AccountingPeriod($wegOne, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $periodTwo2024 = new AccountingPeriod($wegTwo, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $periodTwo2025 = new AccountingPeriod($wegTwo, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        foreach ([$wegTwo, $user, $periodOne2024, $periodTwo2024, $periodTwo2025] as $entity) {
            $manager->persist($entity);
        }
        $manager->flush();

        $hash = str_repeat('c', 64);
        $cases = [
            [$wegOne, $periodOne2024, 901],
            [$wegOne, $periodOne2025, 902],
            [$wegTwo, $periodTwo2024, 903],
            [$wegTwo, $periodTwo2025, 904],
        ];
        foreach ($cases as [$weg, $period, $sourceId]) {
            $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits(10000), AccountingCategory::OperatingCost, AccountingEntryType::Expense, $period->getStartDate(), null, null, null, 'synthetic_shadow', null, new \DateTimeImmutable());
            $manager->persist($entry);
            $manager->flush();
            $manager->persist(new LegacySourceMapping(LegacyWegSource::Rechnung, $sourceId, $hash, $weg, $entry, LegacyAccountingTargetRole::InvoicePosition, 'invoice:' . $sourceId, $user, new \DateTimeImmutable()));
        }
        $manager->flush();
        $before = (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_source_mapping');
        $comparator = new LegacyCanonicalSourceComparator();
        $repository = new LegacySourceMappingRepository($this->registry($manager));
        foreach ($cases as [$weg, $period, $sourceId]) {
            $otherSource = $weg === $wegOne ? 903 : 901;
            $preview = ['weg_id' => $weg->getId(), 'period_id' => $period->getId(), 'rows' => [
                ['decision' => 'accepted', 'source_type' => 'invoice', 'source_id' => $sourceId, 'source_sha256' => $hash],
                ['decision' => 'accepted', 'source_type' => 'invoice', 'source_id' => $otherSource, 'source_sha256' => $hash],
            ]];
            $result = $comparator->compare($period, $preview, $repository->findBy(['weg' => $weg]));
            self::assertSame(2, $result['checked']);
            self::assertSame(1, $result['matched']);
            self::assertSame('not_backfilled', $result['differences'][0]['code']);
        }
        self::assertSame($before, (int) $manager->getConnection()->fetchOne('SELECT COUNT(*) FROM legacy_source_mapping'));
    }

    /** @return array{EntityManager, LegacyBackfillBatchWriter, LegacyBackfillBatch, array<string, array<string, mixed>>, int, int, int, string, int} */
    private function fixture(string $mode = 'payment'): array
    {
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        $classes = [Weg::class, User::class, WegMembershipRecord::class, AccountingPeriod::class, LegacyBackfillBatch::class, LegacyBackfillBatchItem::class, LegacyWegAssignment::class, WegEinheit::class, Zahlung::class, Rechnung::class, Dienstleister::class, Kostenkonto::class, Zahlungskategorie::class, BankAccount::class, BankTransaction::class, AccountingEntry::class, AccountingEntryRevision::class, AccountingEntryInvoiceLink::class, LegacySourceMapping::class];
        $classes = [...$classes, Dokument::class, DocumentVersion::class, EvidenceReference::class, AccountingEntryEvidence::class];
        (new SchemaTool($manager))->createSchema(array_map($manager->getClassMetadata(...), $classes));
        $registry = $this->registry($manager);
        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $user = (new User())->setEmail('canonical-replay@example.invalid')->setPassword('synthetic-hash');
        $manager->persist($weg);
        $manager->persist($user);
        $manager->flush();
        $manager->persist(new WegMembershipRecord($user, $weg, [WegMembershipRole::Accountant]));
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $manager->persist($period);

        $invoice = (new Rechnung())->setBetragMitSteuern('100.00')->setDatumLeistung(new \DateTime('2025-06-01'))->setAusstehend(true);
        $payment = (new Zahlung())->setBetrag('-100.00')->setDatum(new \DateTime('2025-06-01'))->setBezeichnung('Synthetic linked payment');
        if ('payment' === $mode) {
            $payment->setRechnung($invoice);
        }
        $manager->persist($invoice);
        $manager->persist($payment);
        $manager->flush();
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Rechnung, (int) $invoice->getId(), $weg));
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));

        $projectDir = '/tmp';
        $document = null;
        if ('document' === $mode) {
            $projectDir = sys_get_temp_dir() . '/homeadmin24-backfill-' . bin2hex(random_bytes(6));
            mkdir($projectDir . '/data/dokumente/uploads', 0700, true);
            file_put_contents($projectDir . '/data/dokumente/uploads/source.bin', 'synthetic immutable source bytes');
            $document = (new Dokument())->setDateiname('synthetic.bin')->setDateipfad('uploads/source.bin')->setWeg($weg);
            $manager->persist($document);
        }

        $entry = null;
        if (\in_array($mode, ['payment', 'document'], true)) {
            $entry = new AccountingEntry($weg, $period, Money::fromMinorUnits(10000), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-06-01'), null, null, null, 'legacy_rechnung', null, new \DateTimeImmutable());
            $manager->persist($entry);
            $manager->flush();
        }

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $membership = new WegMembershipAccess($security, new WegMembershipRecordRepository($registry));
        $documentVersionService = 'document' === $mode
            ? new DocumentVersionService($manager, $security, $membership, new DocumentVersionRepository($registry), new DocumentVersionStorage($projectDir), $projectDir)
            : (new \ReflectionClass(DocumentVersionService::class))->newInstanceWithoutConstructor();
        $evidenceService = 'document' === $mode
            ? new AccountingEntryEvidenceService($manager, $security, $membership, new AccountingEntryEvidenceRepository($registry))
            : (new \ReflectionClass(AccountingEntryEvidenceService::class))->newInstanceWithoutConstructor();
        $applier = new CanonicalLegacyBackfillOperationApplier(
            $manager,
            new LegacyWegAssignmentRepository($registry),
            new BankTransactionRepository($registry),
            new LegacySourceMappingRepository($registry),
            $documentVersionService,
            $evidenceService,
            $membership,
            $projectDir,
        );
        $writer = new LegacyBackfillBatchWriter(
            $manager,
            $security,
            $membership,
            new LegacyBackfillBatchRepository($registry),
            new LegacyBackfillBatchItemRepository($registry),
            $applier,
        );
        $invoiceWegId = $weg->getId();
        if ('payment' === $mode) {
            $sourceHash = LegacyBackfillSourceFingerprint::payment($payment, null, $invoiceWegId, []);
            $operation = ['source_sha256' => $sourceHash, 'target_entry_id' => $entry?->getId(), 'expected_target_revision' => 1];
            $sourceType = 'payment';
            $sourceId = (int) $payment->getId();
        } elseif ('payment_new' === $mode) {
            $sourceHash = LegacyBackfillSourceFingerprint::payment($payment, null, null, []);
            $operation = [
                'source_sha256' => $sourceHash,
                'entry' => ['amount_minor_units' => 10000, 'amount_basis' => 'cost_from_bank_movement', 'category' => AccountingCategory::OperatingCost->value, 'entry_type' => AccountingEntryType::Expense->value, 'booking_date' => '2025-06-01', 'service_start' => null, 'service_end' => null, 'confidence_basis_points' => null],
            ];
            $sourceType = 'payment';
            $sourceId = (int) $payment->getId();
        } elseif ('document' === $mode) {
            $file = DocumentStoragePath::requireExistingFile($projectDir, $document?->getDateipfad());
            $sourceHash = LegacyBackfillSourceFingerprint::document($document, hash_file('sha256', $file));
            $operation = ['source_sha256' => $sourceHash, 'target_entry_id' => $entry?->getId(), 'expected_target_revision' => 1, 'document_version' => 1, 'field' => AccountingEntryField::Amount->value];
            $sourceType = 'document';
            $sourceId = (int) $document?->getId();
        } else {
            $sourceHash = LegacyBackfillSourceFingerprint::invoice($invoice);
            $operation = [
                'source_sha256' => $sourceHash,
                'entry' => ['amount_minor_units' => 10000, 'amount_basis' => 'invoice_total', 'category' => AccountingCategory::OperatingCost->value, 'entry_type' => AccountingEntryType::Expense->value, 'booking_date' => '2025-06-01', 'service_start' => null, 'service_end' => null, 'confidence_basis_points' => null],
                'invoice_position_key' => 'invoice:' . $invoice->getId() . ':' . mb_substr($sourceHash, 0, 32),
                'invoice_link_role' => \App\Accounting\Value\AccountingEntryInvoiceLinkRole::CostSource->value,
                'invoice_allocated_minor_units' => null,
            ];
            $sourceType = 'invoice';
            $sourceId = (int) $invoice->getId();
        }
        $operation['operation_sha256'] = LegacyBackfillOperationFingerprint::hash($operation);
        $batch = $writer->prepare($weg, $period, str_repeat('d', 64), str_repeat('e', 64), [[
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'source_sha256' => $sourceHash,
            'operation_sha256' => $operation['operation_sha256'],
        ]]);

        return [$manager, $writer, $batch, [$sourceType . ':' . $sourceId => $operation], (int) ($entry?->getId() ?? 0), (int) $payment->getId(), (int) $invoice->getId(), $projectDir, (int) ($document?->getId() ?? 0)];
    }

    private function registry(EntityManager $manager): ManagerRegistry
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return $registry;
    }

    private function removeTree(string $path): void
    {
        if (!str_starts_with($path, sys_get_temp_dir() . '/homeadmin24-backfill-') || !is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
