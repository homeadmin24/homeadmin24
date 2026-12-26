<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Exception\AccountingPeriodNotReady;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\EvidenceSourceType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\SettlementAllocationStatus;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\EvidenceReference;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\BankkontoTyp;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use App\Entity\Zahlung;
use App\Repository\Accounting\AccountingEntryPaymentAllocationRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\AccountingPeriodLifecycle;
use App\Service\Accounting\CanonicalAccountingPeriodReadiness;
use App\Service\Accounting\EntryEvidenceCheck;
use App\Service\Accounting\LegacyPeriodSourceReader;
use App\Service\Accounting\SettlementAllocationService;
use App\Tests\Support\RepositoryContainer;
use Doctrine\Bundle\DoctrineBundle\Repository\ContainerRepositoryFactory;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class AccountingPeriodReadinessTest extends TestCase
{
    private EntityManager $manager;
    private Weg $weg;
    private User $user;
    private AccountingPeriod $period;
    private Zahlung $payment;
    private AccountingEntry $entry;
    private CanonicalAccountingPeriodReadiness $readiness;
    private AccountingPeriodLifecycle $lifecycle;
    private WegMembershipAccess $access;
    private Security $security;
    private ManagerRegistry&MockObject $registry;

    /** One payment, taken over into one confirmed entry whose amount and date are proven. */
    protected function setUp(): void
    {
        $this->registry = $this->createMock(ManagerRegistry::class);
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->setRepositoryFactory(new ContainerRepositoryFactory(new RepositoryContainer($this->registry)));
        $this->manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
        $this->registry->method('getManagerForClass')->willReturn($this->manager);

        $this->weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $this->user = (new User())->setEmail('readiness@example.invalid')->setPassword('synthetic-hash');
        $this->period = new AccountingPeriod($this->weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $this->payment = $this->payment('2025-06-01');
        $this->save($this->weg, $this->user, $this->period, $this->payment);
        $this->save(new WegMembershipRecord($this->user, $this->weg, [WegMembershipRole::Accountant]));
        $this->assign(LegacyWegSource::Zahlung, $this->payment->getId());
        $this->entry = $this->entry();
        $this->entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        $this->map($this->payment, $this->entry);
        $this->prove($this->entry, AccountingEntryField::Amount, '100.00');
        $this->prove($this->entry, AccountingEntryField::BookingDate, '2025-06-01');

        $this->security = $this->createMock(Security::class);
        $this->security->method('getUser')->willReturn($this->user);
        $this->access = new WegMembershipAccess($this->security, new WegMembershipRecordRepository($this->registry));
        $reader = new LegacyPeriodSourceReader($this->manager, new LegacyWegAssignmentRepository($this->registry), '/tmp');
        $this->readiness = new CanonicalAccountingPeriodReadiness($this->manager, $reader, new LegacyBackfillPreviewPlanner(), new EntryEvidenceCheck($this->manager));
        $this->lifecycle = new AccountingPeriodLifecycle($this->manager, $this->security, $this->access, $this->readiness);
    }

    public function testCompletePeriodCanBeClosedAndIsThenLocked(): void
    {
        self::assertSame([], $this->readiness->blockers($this->period));

        $this->lifecycle->transition($this->period, AccountingPeriodStatus::Reconciliation, 'Abstimmung');
        $this->lifecycle->transition($this->period, AccountingPeriodStatus::Ready, 'Vollständig');
        $this->lifecycle->transition($this->period, AccountingPeriodStatus::Closed, 'Beschlossen');

        self::assertSame(AccountingPeriodStatus::Closed, $this->period->getStatus());
        self::assertNotNull($this->period->getLockedAt());
        self::assertSame(3, (int) $this->manager->getConnection()->fetchOne('SELECT COUNT(*) FROM accounting_period_status_change'));
        $this->expectException(\DomainException::class);
        $this->entry->review(ReviewStatus::Rejected, new \DateTimeImmutable());
    }

    public function testClosingChecksAgainAfterThePeriodWasMarkedReady(): void
    {
        $this->lifecycle->transition($this->period, AccountingPeriodStatus::Reconciliation, 'Abstimmung');
        $this->lifecycle->transition($this->period, AccountingPeriodStatus::Ready, 'Vollständig');
        $this->entry();

        try {
            $this->lifecycle->transition($this->period, AccountingPeriodStatus::Closed, 'Beschlossen');
            self::fail('An open entry must prevent closing.');
        } catch (AccountingPeriodNotReady $exception) {
            self::assertStringContainsString('Buchungen noch nicht geprüft: 1', $exception->getMessage());
        }
        self::assertSame('ready', $this->manager->getConnection()->fetchOne('SELECT status FROM accounting_period'));
    }

    public function testAnEmptyPeriodIsNotComplete(): void
    {
        $empty = new AccountingPeriod($this->weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $this->save($empty);

        self::assertSame(['Es gibt noch keine bestätigte Buchung in dieser Periode.'], $this->readiness->blockers($empty));
    }

    public function testAStoredDocumentWithoutAReviewedValueIsNoEvidence(): void
    {
        $entry = $this->entry();
        $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        $this->prove($entry, AccountingEntryField::Amount, null);

        $this->assertBlockers([
            'Buchungen ohne Nachweis für den Betrag: 1 (Nr. ' . $entry->getId() . ')',
            'Buchungen ohne Nachweis für das Buchungsdatum: 1 (Nr. ' . $entry->getId() . ')',
        ]);
    }

    public function testEveryPaymentAndInvoiceOfThePeriodMustBeTakenOver(): void
    {
        $payment = $this->payment('2025-12-31');
        $invoice = (new Rechnung())->setBetragMitSteuern('50.00')->setAusstehend(true)->setDatumLeistung(new \DateTime('2025-01-01'));
        $otherYear = $this->payment('2026-01-01');
        $simulation = $this->payment('2025-03-01')->setIsSimulation(true);
        $this->save($payment, $invoice, $otherYear, $simulation);
        foreach ([$payment, $otherYear, $simulation] as $source) {
            $this->assign(LegacyWegSource::Zahlung, $source->getId());
        }
        $this->assign(LegacyWegSource::Rechnung, $invoice->getId());

        $this->assertBlockers([
            'Noch nicht als Buchung übernommen: 2 (Rechnung ' . $invoice->getId() . ', Zahlung ' . $payment->getId() . ')',
            'Rechnungsbetrag nicht vollständig durch Buchungen gedeckt: 1 (Rechnung ' . $invoice->getId() . ')',
        ]);
    }

    public function testRowsWithoutAWegAreReportedInsteadOfIgnored(): void
    {
        $this->save($this->payment('2025-02-01'), $this->payment('2024-02-01'), (new Rechnung())->setBetragMitSteuern('50.00')->setAusstehend(true)->setDatumLeistung(new \DateTime('2025-01-01')));

        $this->assertBlockers([
            'Zahlungen aus diesem Zeitraum ohne WEG-Zuordnung: 1',
            'Rechnungen aus diesem Zeitraum ohne WEG-Zuordnung: 1',
        ]);
    }

    public function testAPaymentChangedAfterTheTakeoverBlocks(): void
    {
        $this->payment->setBetrag('-120.00');
        $this->manager->flush();

        $this->assertBlockers(['Nach der Übernahme geändert: 1 (Zahlung ' . $this->payment->getId() . ')']);
    }

    public function testAPaymentWhoseEntryWasRejectedBlocks(): void
    {
        $payment = $this->payment('2025-07-01');
        $this->save($payment);
        $this->assign(LegacyWegSource::Zahlung, $payment->getId());
        $rejected = $this->entry();
        $rejected->review(ReviewStatus::Rejected, new \DateTimeImmutable());
        $this->map($payment, $rejected);

        $this->assertBlockers(['Zugehörige Buchung nicht bestätigt: 1 (Zahlung ' . $payment->getId() . ')']);
    }

    public function testBankTransactionsMustBeFullyAllocatedAndStayLockedAfterClosing(): void
    {
        $account = new BankAccount($this->weg, BankkontoTyp::HAUSGELD, BankAccount::fingerprint('DE-READINESS'), null, new \DateTimeImmutable(), $this->user);
        $bank = new BankTransaction($account, BankTransactionSource::Csv, str_repeat('d', 64), 'row=1', Money::fromMinorUnits(-10_000), new \DateTimeImmutable('2025-06-01'), null, null, null, null, null, null, new \DateTimeImmutable(), $this->user);
        $this->save($account, $bank);
        $this->allocate($bank, -6_000);
        $this->assertBlockers(['Bankumsätze nicht vollständig zugeordnet: 1 (Nr. ' . $bank->getId() . ')']);

        $this->allocate($bank, -4_000);
        self::assertSame([], $this->readiness->blockers($this->period));

        foreach ([AccountingPeriodStatus::Reconciliation, AccountingPeriodStatus::Ready, AccountingPeriodStatus::Closed] as $status) {
            $this->lifecycle->transition($this->period, $status, 'Abschluss');
        }
        $allocations = new SettlementAllocationService($this->manager, $this->security, $this->access, new AccountingEntryPaymentAllocationRepository($this->registry));
        $this->expectExceptionMessage('closed accounting period');
        $allocations->propose($this->entry, $bank, Money::fromMinorUnits(-1_000));
    }

    /** @param list<string> $expected */
    private function assertBlockers(array $expected): void
    {
        self::assertSame($expected, $this->readiness->blockers($this->period));
    }

    private function payment(string $date): Zahlung
    {
        return (new Zahlung())->setBetrag('-100.00')->setDatum(new \DateTime($date))->setBezeichnung('Synthetic payment');
    }

    private function entry(): AccountingEntry
    {
        $entry = new AccountingEntry($this->weg, $this->period, Money::fromMinorUnits(10_000), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-06-01'), null, null, null, 'synthetic', null, new \DateTimeImmutable());
        $this->save($entry);

        return $entry;
    }

    private function assign(LegacyWegSource $type, ?int $id): void
    {
        $this->save(new LegacyWegAssignment($type, (int) $id, $this->weg));
    }

    private function map(Zahlung $payment, AccountingEntry $entry): void
    {
        $this->save(new LegacySourceMapping(LegacyWegSource::Zahlung, (int) $payment->getId(), LegacyBackfillSourceFingerprint::payment($payment, null, null, []), $this->weg, $entry, LegacyAccountingTargetRole::PaymentOrigin, 'payment:' . $payment->getId(), $this->user, new \DateTimeImmutable()));
    }

    private function prove(AccountingEntry $entry, AccountingEntryField $field, ?string $value): void
    {
        $reference = new EvidenceReference($this->weg, EvidenceSourceType::Manual, null, null, $value, null, null, null, null, null === $value ? 'No value was reviewed.' : null, $this->user, new \DateTimeImmutable());
        $this->save($reference, new AccountingEntryEvidence($entry, $reference, $field, new \DateTimeImmutable()));
    }

    private function allocate(BankTransaction $bank, int $amount): void
    {
        $allocation = new AccountingEntryPaymentAllocation($this->entry, $bank, Money::fromMinorUnits($amount), $this->user, new \DateTimeImmutable());
        $allocation->review(SettlementAllocationStatus::Confirmed, $this->user, new \DateTimeImmutable());
        $this->save($allocation);
    }

    private function save(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
    }
}
