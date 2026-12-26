<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Accounting\Exception\PeriodTakeoverConflict;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\EntryKind;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Dokument;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Repository\Accounting\AccountingEntryEvidenceRepository;
use App\Repository\Accounting\AccountingEntryInvoiceLinkRepository;
use App\Repository\Accounting\DocumentVersionRepository;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingEntryEvidenceService;
use App\Service\Accounting\AccountingEntryInvoiceLinkService;
use App\Service\Accounting\AccountingEntryService;
use App\Service\Accounting\AccountingPeriodLifecycle;
use App\Service\Accounting\BankExportEvidenceFinder;
use App\Service\Accounting\CanonicalAccountingPeriodReadiness;
use App\Service\Accounting\DocumentVersionService;
use App\Service\Accounting\DocumentVersionStorage;
use App\Service\Accounting\EntryEvidenceCheck;
use App\Service\Accounting\LegacyPeriodSourceReader;
use App\Service\Accounting\LegacySourceMappingService;
use App\Service\Accounting\PeriodTakeoverReader;
use App\Service\Accounting\PeriodTakeoverService;
use App\Tests\Support\RepositoryContainer;
use Doctrine\Bundle\DoctrineBundle\Repository\ContainerRepositoryFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class PeriodTakeoverServiceTest extends TestCase
{
    private const string HEADER = '"Auftragskonto";"Buchungstag";"Valutadatum";"Buchungstext";"Verwendungszweck";"";"";"";"";"";"";"";"";"";"Betrag";"Waehrung";"Info"' . "\n";

    private EntityManager $manager;
    private Weg $weg;
    private User $user;
    private AccountingPeriod $period;
    private PeriodTakeoverReader $reader;
    private PeriodTakeoverService $takeover;
    private CanonicalAccountingPeriodReadiness $readiness;
    private AccountingPeriodLifecycle $lifecycle;
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/ha24-takeover-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/data/dokumente/bank-statements', 0700, true);
        $registry = $this->createMock(ManagerRegistry::class);
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->setRepositoryFactory(new ContainerRepositoryFactory(new RepositoryContainer($registry)));
        $this->manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $registry->method('getManagerForClass')->willReturn($this->manager);

        $this->weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $this->user = (new User())->setEmail('takeover@example.invalid')->setPassword('synthetic-hash');
        $this->period = new AccountingPeriod($this->weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $this->save($this->weg, $this->user, $this->period);
        $this->save(new WegMembershipRecord($this->user, $this->weg, [WegMembershipRole::Accountant]));

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($this->user);
        $access = new WegMembershipAccess($security, new WegMembershipRecordRepository($registry));
        $assignments = new LegacyWegAssignmentRepository($registry);
        $legacyAccess = new LegacyWegAccess($access, $assignments, new WegRepository($registry));
        $sources = new LegacyPeriodSourceReader($this->manager, $assignments, $this->projectDir);
        $evidence = new EntryEvidenceCheck($this->manager);
        $planner = new LegacyBackfillPreviewPlanner();
        $this->reader = new PeriodTakeoverReader($this->manager, $sources, $planner, $evidence);
        $this->readiness = new CanonicalAccountingPeriodReadiness($this->manager, $sources, $planner, $evidence);
        $this->lifecycle = new AccountingPeriodLifecycle($this->manager, $security, $access, $this->readiness);
        $this->takeover = new PeriodTakeoverService(
            $this->manager,
            $access,
            $this->reader,
            new AccountingEntryService($this->manager, $security, $access),
            new LegacySourceMappingService($this->manager, $security, $legacyAccess, new LegacySourceMappingRepository($registry)),
            new AccountingEntryInvoiceLinkService($this->manager, $legacyAccess, new AccountingEntryInvoiceLinkRepository($registry)),
            new AccountingEntryEvidenceService($this->manager, $security, $access, new AccountingEntryEvidenceRepository($registry)),
            new DocumentVersionService($this->manager, $security, $access, new DocumentVersionRepository($registry), new DocumentVersionStorage($this->projectDir), $this->projectDir),
            new BankExportEvidenceFinder($this->manager, $assignments, $this->projectDir),
            $this->projectDir,
        );
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testInstalmentsAndSinglePaymentsLeadToAClosedPeriod(): void
    {
        $invoice = $this->invoice('200.00', '2025-01-01');
        $first = $this->payment('-100.00', '2025-02-01', $invoice);
        $second = $this->payment('-100.00', '2025-03-01', $invoice);
        $income = $this->payment('300.00', '2025-04-01');
        self::assertSame([], $this->reader->read($this->period)['invoices']);

        $kinds = [$first->getId() => EntryKind::Cost, $second->getId() => EntryKind::Cost, $income->getId() => EntryKind::Income];
        self::assertSame(3, $this->takeover->take($this->period, $kinds, []));
        self::assertSame(0, $this->takeover->take($this->period, $kinds, []));

        $entries = $this->entries();
        self::assertSame([10_000, 10_000, 30_000], array_map(static fn (AccountingEntry $entry): int => $entry->getAmount()->minorUnits(), $entries));
        self::assertCount(2, $this->manager->getRepository(AccountingEntryInvoiceLink::class)->findAll());
        self::assertSame(0, $this->takeover->confirm($this->period, $this->ids()), 'Entries without evidence must not be confirmed.');

        self::assertSame(3, $this->takeover->proveManually($this->period, $this->ids(), null, 'Kontoauszug 1, Blatt 1'));
        self::assertSame(3, $this->takeover->confirm($this->period, $this->ids()));
        self::assertSame([], $this->readiness->blockers($this->period));
        foreach ([AccountingPeriodStatus::Reconciliation, AccountingPeriodStatus::Ready, AccountingPeriodStatus::Closed] as $status) {
            $this->lifecycle->transition($this->period, $status, 'Abschluss');
        }

        $this->expectException(PeriodTakeoverConflict::class);
        $this->takeover->reject($this->period, (int) $entries[0]->getId(), 'Zu spät');
    }

    public function testOnlyTheUnpaidRestOfAnInvoiceBecomesAnEntryAndGivesWayToALaterPayment(): void
    {
        $invoice = $this->invoice('150.00', '2025-05-01');
        $payment = $this->payment('-100.00', '2025-05-02', $invoice);
        self::assertSame(5_000, $this->reader->read($this->period)['invoices'][0]['open']->minorUnits());
        self::assertSame(2, $this->takeover->take($this->period, [$payment->getId() => EntryKind::Cost], [(int) $invoice->getId()]));
        $this->proveAndConfirm();
        self::assertSame([], $this->readiness->blockers($this->period));

        $late = $this->payment('-50.00', '2025-06-02', $invoice);
        $this->takeover->take($this->period, [$late->getId() => EntryKind::Cost], []);

        [, $rest] = $this->entries();
        self::assertSame(ReviewStatus::Rejected, $rest->getReviewStatus());
        self::assertSame([], $this->reader->read($this->period)['invoices']);
        $this->proveAndConfirm();
        self::assertSame([], $this->readiness->blockers($this->period));
    }

    public function testARejectedRestReleasesTheInvoiceAndCanBeTakenAgain(): void
    {
        $invoice = $this->invoice('80.00', '2025-05-01');
        $this->takeover->take($this->period, [], [(int) $invoice->getId()]);
        $this->takeover->reject($this->period, $this->ids()[0], 'Doppelt erfasst');

        self::assertSame([], $this->manager->getRepository(AccountingEntryInvoiceLink::class)->findAll());
        self::assertSame(1, $this->takeover->take($this->period, [], [(int) $invoice->getId()]));
    }

    public function testAChangedPaymentUpdatesItsEntryInsteadOfCountingTwice(): void
    {
        $invoice = $this->invoice('100.00', '2025-05-01');
        $payment = $this->payment('-100.00', '2025-05-02', $invoice);
        $this->takeover->take($this->period, [$payment->getId() => EntryKind::Cost], []);
        $this->proveAndConfirm();

        $payment->setBetrag('-120.00');
        $invoice->setBetragMitSteuern('120.00');
        $this->manager->flush();
        self::assertSame('changed', $this->reader->read($this->period)['entries'][0]['state']);
        $this->takeover->refresh($this->period, [(int) $payment->getId()]);

        self::assertCount(1, $this->entries());
        self::assertSame(12_000, $this->entries()[0]->getAmount()->minorUnits());
        self::assertSame(ReviewStatus::Proposed, $this->entries()[0]->getReviewStatus());
        self::assertSame(0, $this->takeover->confirm($this->period, $this->ids()), 'The evidence belongs to the old amount.');
        $this->proveAndConfirm();
        self::assertSame([], $this->readiness->blockers($this->period));
    }

    public function testAPaymentMovedToAnotherYearMustBeRejectedThereFirst(): void
    {
        $payment = $this->payment('-100.00', '2025-12-30');
        $this->takeover->take($this->period, [$payment->getId() => EntryKind::Cost], []);
        $payment->setAbrechnungsjahrZuordnung(2026);
        $next = new AccountingPeriod($this->weg, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-12-31'));
        $this->save($next);

        $entryId = $this->ids()[0];
        self::assertContains('Buchungen, deren Zahlung oder Rechnung nicht mehr zu dieser Periode gehört: 1 (Nr. ' . $entryId . ')', $this->readiness->blockers($this->period));
        try {
            $this->takeover->take($next, [$payment->getId() => EntryKind::Cost], []);
            self::fail('The payment would count twice.');
        } catch (PeriodTakeoverConflict $conflict) {
            self::assertStringContainsString('dort zuerst zurückweisen', $conflict->getMessage());
        }
        $this->takeover->reject($this->period, $entryId, 'Gehört zu 2026');
        self::assertSame(1, $this->takeover->take($next, [$payment->getId() => EntryKind::Cost], []));
    }

    public function testBankExportRowsProveOnlyUnambiguousPayments(): void
    {
        $edited = $this->payment('-39.00', '2025-06-20', null, 'Strom, Text geändert');
        $same = [$this->payment('-4.90', '2025-07-01', null, 'Entgelt'), $this->payment('-4.90', '2025-07-01', null, 'Entgelt')];
        $ambiguous = [$this->payment('-180.00', '2025-08-01', null, 'A'), $this->payment('-180.00', '2025-08-01', null, 'B')];
        $split = $this->payment('-10.00', '2025-09-01');
        $this->bankExport([['20.06.25', 'STROM 123', '-39,00'], ['01.07.25', 'Entgelt', '-4,90'], ['01.07.25', 'Entgelt ', '-4,90'], ['01.08.25', 'X', '-180,00'], ['01.08.25', 'Y', '-180,00'], ['01.09.25', 'Synthetic payment', '-15,00']]);
        $payments = [$edited, ...$same, ...$ambiguous, $split];
        $this->takeover->take($this->period, array_fill_keys(array_map(static fn (Zahlung $payment): int => (int) $payment->getId(), $payments), EntryKind::Cost), []);

        self::assertSame(3, $this->takeover->proveByBankExport($this->period, $this->ids()));
        self::assertSame(0, $this->takeover->proveByBankExport($this->period, $this->ids()));
        $locators = array_map(static fn (AccountingEntryEvidence $link): ?string => $link->getEvidenceReference()->getLocator(), $this->manager->getRepository(AccountingEntryEvidence::class)->findAll());
        self::assertSame(['Dokument 1, Zeile 2', 'Dokument 1, Zeile 3', 'Dokument 1, Zeile 4'], array_values(array_unique($locators)));
        self::assertSame(3, $this->takeover->confirm($this->period, $this->ids()));
    }

    public function testAStoredDocumentIsKeptAsEvidenceOnce(): void
    {
        $document = $this->bankExport([['01.02.25', 'X', '-1,00']]);
        foreach (['2025-02-01', '2025-03-01'] as $date) {
            $payment = $this->payment('-100.00', $date);
            $this->takeover->take($this->period, [$payment->getId() => EntryKind::Cost], []);
            $this->takeover->proveManually($this->period, $this->ids(), $document, 'Blatt 1');
        }

        self::assertCount(1, $this->manager->getRepository(DocumentVersion::class)->findAll());
        self::assertSame(2, $this->takeover->confirm($this->period, $this->ids()));
    }

    public function testAnotherKindNeedsANewConfirmation(): void
    {
        $payment = $this->payment('-100.00', '2025-05-02');
        $this->takeover->take($this->period, [$payment->getId() => EntryKind::Cost], []);
        $this->proveAndConfirm();
        $this->takeover->propose($this->period, $this->ids()[0], EntryKind::Transfer, 'Interne Umbuchung');

        $entry = $this->entries()[0];
        self::assertSame(-10_000, $entry->getAmount()->minorUnits());
        self::assertSame(ReviewStatus::Proposed, $entry->getReviewStatus());
        self::assertSame(1, $this->takeover->confirm($this->period, $this->ids()));
    }

    public function testReadersCannotChangeAnything(): void
    {
        $payment = $this->payment('-100.00', '2025-05-02');
        $this->manager->getConnection()->executeStatement("UPDATE weg_membership SET roles = '[\"viewer\"]'");
        $this->manager->clear();
        $period = $this->manager->find(AccountingPeriod::class, $this->period->getId());
        self::assertInstanceOf(AccountingPeriod::class, $period);

        $this->expectException(AccessDeniedException::class);
        $this->takeover->take($period, [(int) $payment->getId() => EntryKind::Cost], []);
    }

    private function proveAndConfirm(): void
    {
        $this->takeover->proveManually($this->period, $this->ids(), null, 'Kontoauszug 1');
        $this->takeover->confirm($this->period, $this->ids());
    }

    /** @return list<AccountingEntry> */
    private function entries(): array
    {
        return $this->manager->getRepository(AccountingEntry::class)->findBy(['period' => $this->period], ['id' => 'ASC']);
    }

    /** @return list<int> */
    private function ids(): array
    {
        return array_map(static fn (AccountingEntry $entry): int => (int) $entry->getId(), $this->entries());
    }

    private function payment(string $amount, string $date, ?Rechnung $invoice = null, string $text = 'Synthetic payment'): Zahlung
    {
        $payment = (new Zahlung())->setBetrag($amount)->setDatum(new \DateTime($date))->setBezeichnung($text)->setRechnung($invoice);
        $this->save($payment);
        $this->save(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $this->weg));

        return $payment;
    }

    private function invoice(string $amount, string $date): Rechnung
    {
        $invoice = (new Rechnung())->setBetragMitSteuern($amount)->setAusstehend(true)->setDatumLeistung(new \DateTime($date));
        $this->save($invoice);
        $this->save(new LegacyWegAssignment(LegacyWegSource::Rechnung, (int) $invoice->getId(), $this->weg));

        return $invoice;
    }

    /** @param list<array{string, string, string}> $rows date, purpose and amount */
    private function bankExport(array $rows): Dokument
    {
        $content = self::HEADER;
        foreach ($rows as [$date, $purpose, $amount]) {
            $content .= \sprintf('"DE00";"%s";"%s";"BUCHUNG";"%s";"";"";"";"";"";"";"";"";"";"%s";"EUR";"Umsatz gebucht"' . "\n", $date, $date, $purpose, $amount);
        }
        file_put_contents($this->projectDir . '/data/dokumente/bank-statements/export.csv', $content);
        $document = (new Dokument())->setDateiname('export.csv')->setDateipfad('bank-statements/export.csv')->setDateityp('csv')->setDategroesse(mb_strlen($content))->setUploadDatum(new \DateTime('2025-12-31'))->setKategorie('bank-statements')->setWeg($this->weg);
        $this->save($document);

        return $document;
    }

    private function save(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
    }
}
