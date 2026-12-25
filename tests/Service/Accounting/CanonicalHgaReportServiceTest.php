<?php

declare(strict_types=1);

namespace App\Tests\Service\Accounting;

use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\WegMembershipRole;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\HeizWasserkosten;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegEinheitVorauszahlung;
use App\Entity\WegMembershipRecord;
use App\Entity\WegWirtschaftsplanConfig;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\CanonicalHgaReportService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CanonicalHgaReportServiceTest extends TestCase
{
    public function testCompleteReportUsesCanonicalAmountsAndFrozenExternalCostsAndAdvances(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        self::assertArrayNotHasKey('zahlung', $payload['tables']);
        self::assertArrayNotHasKey('betrag', $payload['accounting_payments'][0]['metadata']);
        $result = $service->generate($this->snapshot($period, $actor, $payload));
        $report = $result['reports']['0001'];
        self::assertEqualsWithDelta(123.45, $report['costs']['gesamtkosten'], 0.000001);
        self::assertEqualsWithDelta(120.00, $report['payments']['soll'], 0.000001);
        self::assertEqualsWithDelta(100.00, $report['payments']['ist'], 0.000001);
        self::assertEqualsWithDelta(10.00, $report['external_costs']['heating']['unit_share'], 0.000001);
        self::assertEqualsWithDelta(20.00, $report['external_costs']['water']['unit_share'], 0.000001);
        self::assertEqualsWithDelta(5.00, $report['external_costs']['co2']['unit_share'], 0.000001);
        self::assertEqualsWithDelta(158.45, $report['calculated_totals']['unit']['gesamtkosten'], 0.000001);
        self::assertEqualsWithDelta(38.45, $report['calculated_totals']['balance']['abrechnungsspitze'], 0.000001);
        self::assertArrayHasKey('payment_details', $report['payments']);
        self::assertArrayHasKey('vermoegen_abgrenzung', $report);
        self::assertArrayHasKey('tax_deductible', $report);
        self::assertSame('exact_cents_rounded_once_v1', $result['provenance']['calculation_contract']);
        self::assertFalse($result['provenance']['release_ready']);
        self::assertSame(0, $result['provenance']['live_database_reads_during_projection']);
        self::assertSame(2, $result['provenance']['payment_count']);
    }

    public function testTenantReportCountsByAssignedYearInsteadOfPaymentDate(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['accounting_payments'][0]['metadata']['abrechnungsjahr_zuordnung'] = 2024;
        $snapshot = $this->snapshot($period, $actor, $payload);

        $owner = $service->generate($snapshot)['reports']['0001'];
        $tenant = $service->generate($snapshot, 'mieter')['reports']['0001'];
        self::assertSame('mieter', $tenant['reportType']);
        self::assertSame(123.45, $owner['costs']['gesamtkosten']);
        self::assertSame(0.0, $tenant['costs']['gesamtkosten']);
        self::assertSame(30.0, $tenant['exact_totals_mieter']['umlagefaehig']);
        self::assertSame($snapshot->getCreatedAt(), $tenant['calculation_date']);
    }

    /** @dataProvider reportTypes */
    public function testPaymentsOnTheFirstAndLastDayOfTheYearCount(string $type): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        foreach (['2025-01-01', '2025-12-31'] as $date) {
            foreach ([0, 1] as $index) {
                $payload['accounting_payments'][$index]['metadata'] = ['datum' => $date, 'abrechnungsjahr_zuordnung' => null] + $payload['accounting_payments'][$index]['metadata'];
            }
            $report = $service->generate($this->snapshot($period, $actor, $payload), $type)['reports']['0001'];
            self::assertSame(123.45, $report['costs']['gesamtkosten'], $date);
            self::assertSame(100.0, $report['payments']['ist'], $date);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function reportTypes(): iterable
    {
        yield 'owner' => ['eigentuemer'];
        yield 'tenant' => ['mieter'];
    }

    public function testUnknownReportTypeIsRejected(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $this->expectException(\InvalidArgumentException::class);
        $service->generate($this->snapshot($period, $actor, $payload), 'verwalter');
    }

    public function testChangingCanonicalEntryAmountChangesReportAndAssessment(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $before = $service->generate($this->snapshot($period, $actor, $payload));
        $payload['accounting_payments'][0]['amount_minor_units'] += 100;
        ++$payload['accounting_payments'][0]['entry_revision'];
        $after = $service->generate($this->snapshot($period, $actor, $payload));
        self::assertEqualsWithDelta(1.00, $after['reports']['0001']['costs']['gesamtkosten'] - $before['reports']['0001']['costs']['gesamtkosten'], 0.000001);
        self::assertEqualsWithDelta(1.00, $after['reports']['0001']['calculated_totals']['balance']['abrechnungsspitze'] - $before['reports']['0001']['calculated_totals']['balance']['abrechnungsspitze'], 0.000001);
        self::assertNotSame($before['provenance']['input_snapshot_sha256'], $after['provenance']['input_snapshot_sha256']);
    }

    public function testTamperedStoredSnapshotIsRejected(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $snapshot = $this->snapshot($period, $actor, $payload);
        (new \ReflectionProperty($snapshot, 'payloadJson'))->setValue($snapshot, '{"weg_id":999}');
        $this->expectException(\DomainException::class);
        $service->generate($snapshot);
    }

    public function testForeignWegRowIsRejected(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['tables']['weg_einheit'][0]['weg_id'] = 999;
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testLegacyPaymentTableCannotSupplyFallbackAmounts(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['tables']['zahlung'] = [];
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testMissingPaymentAssignmentIsRejected(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['tables']['legacy_weg_assignment'] = [];
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testSameCanonicalEntryCannotBeCountedForTwoPayments(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['accounting_payments'][1]['entry_id'] = $payload['accounting_payments'][0]['entry_id'];
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testRejectedCanonicalEntryCannotEnterDraft(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['accounting_payments'][0]['review_status'] = 'rejected';
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testMissingMembershipRejectsProjection(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture(false);
        $this->expectException(AccessDeniedException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testAdvanceReferencingMissingUnitIsRejectedInsteadOfSilentlyBecomingZero(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['tables']['weg_einheit_vorauszahlung'][0]['weg_einheit_id'] = 999;
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testPaymentReferencingMissingCostAccountIsRejected(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $payload['accounting_payments'][0]['metadata']['kostenkonto_id'] = 999;
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($period, $actor, $payload));
    }

    public function testAnnualReplayRejectsPartialAccountingPeriod(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $partial = new AccountingPeriod($period->getWeg(), new \DateTimeImmutable('2025-07-01'), new \DateTimeImmutable('2025-12-31'));
        (new \ReflectionProperty($partial, 'id'))->setValue($partial, 99);
        $this->expectException(\DomainException::class);
        $service->generate($this->snapshot($partial, $actor, $payload));
    }

    public function testReportDateIsFrozenToInputVersion(): void
    {
        [$service, $period, $actor, $payload] = $this->fixture();
        $capturedAt = new \DateTimeImmutable('2026-04-29T09:17:17+00:00');
        $snapshot = new AccountingHgaInputSnapshot($period, 'hga-input-v1', $payload, ['source' => 'synthetic'], $actor, $capturedAt);
        $first = $service->generate($snapshot);
        $second = $service->generate($snapshot);
        self::assertSame($capturedAt, $first['reports']['0001']['calculation_date']);
        self::assertSame($first['reports']['0001']['calculation_date'], $second['reports']['0001']['calculation_date']);
    }

    /** @param array<string, mixed> $payload */
    private function snapshot(AccountingPeriod $period, User $actor, array $payload): AccountingHgaInputSnapshot
    {
        return new AccountingHgaInputSnapshot($period, 'hga-input-v1', $payload, ['capture_kind' => 'synthetic_test', 'source_sha256' => str_repeat('a', 64)], $actor, new \DateTimeImmutable());
    }

    /** @return array{CanonicalHgaReportService, AccountingPeriod, User, array<string, mixed>} */
    private function fixture(bool $hasMembership = true): array
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 3) . '/src/Entity'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $configuration);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $weg = (new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('Synthetic address');
        $unit = (new WegEinheit())->setNummer('0001')->setBezeichnung('Synthetic unit')->setHauptwohneinheit(true)->setMiteigentuemer('Synthetic owner')->setMiteigentumsanteile('1000/1000');
        $weg->addEinheit($unit);
        $account = (new Kostenkonto())->setNummer('040100')->setBezeichnung('Synthetic operating cost');
        $category = (new Zahlungskategorie())->setName(Zahlungskategorie::NAME_HAUSGELD_ZAHLUNG)->setIstPositiverBetrag(true);
        $advance = (new WegEinheitVorauszahlung())->setWegEinheit($unit)->setYear(2025)->setMonthlyAmount('10.00')->setYearlyAdvancePayment('120.00');
        $expense = (new Zahlung())->setDatum(new \DateTime('2025-06-01'))->setBezeichnung('Synthetic cost')->setBetrag('-1.00')->setKostenkonto($account)->setAbrechnungsjahrZuordnung(2025);
        $income = (new Zahlung())->setDatum(new \DateTime('2025-06-02'))->setBezeichnung('Synthetic house money')->setBetrag('1.00')->setEigentuemer($unit)->setHauptkategorie($category)->setAbrechnungsjahrZuordnung(2025);
        foreach ([$weg, $unit, $account, $category, $advance, $expense, $income] as $entity) {
            $manager->persist($entity);
        }
        foreach ([2024, 2025, 2026] as $year) {
            $manager->persist(new WegWirtschaftsplanConfig($weg, $year, []));
        }
        foreach ([true, false] as $isTotal) {
            $external = (new HeizWasserkosten())->setWeg($weg)->setJahr(2025)->setIsWegGesamt($isTotal)->setHeizkosten('10.00')->setWasserKosten('20.00')->setSonstigeKosten('5.00');
            if (!$isTotal) {
                $external->setWegEinheit($unit);
            }
            $manager->persist($external);
        }
        $manager->flush();
        foreach ([$expense, $income] as $payment) {
            $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, (int) $payment->getId(), $weg));
        }
        $manager->flush();
        $tables = [];
        foreach (['weg', 'weg_einheit', 'weg_einheit_vorauszahlung', 'weg_wirtschaftsplan_config', 'kostenkonto', 'zahlungskategorie', 'legacy_weg_assignment', 'heiz_wasserkosten'] as $table) {
            $tables[$table] = $manager->getConnection()->fetchAllAssociative('SELECT * FROM ' . $table);
        }
        $payments = [];
        foreach ([[$expense, 12345, 'cost_from_bank_movement'], [$income, 10000, 'bank_movement']] as [$payment, $amount, $basis]) {
            $metadata = $manager->getConnection()->fetchAssociative('SELECT * FROM zahlung WHERE id = ?', [$payment->getId()]);
            self::assertIsArray($metadata);
            unset($metadata['betrag']);
            $payments[] = ['entry_id' => $payment->getId(), 'entry_revision' => 1, 'review_status' => 'proposed', 'source_sha256' => str_repeat('b', 64), 'amount_minor_units' => $amount, 'amount_basis' => $basis, 'metadata' => $metadata];
        }
        $actor = new User();
        (new \ReflectionProperty($actor, 'id'))->setValue($actor, 2);
        $period = new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        (new \ReflectionProperty($period, 'id'))->setValue($period, 1);
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($actor);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $memberships->method('forUserAndWeg')->willReturn($hasMembership ? new WegMembershipRecord($actor, $weg, [WegMembershipRole::Accountant]) : null);
        $service = new CanonicalHgaReportService(new WegMembershipAccess($security, $memberships), \dirname(__DIR__, 3));
        $payload = ['weg_id' => $weg->getId(), 'year' => 2025, 'tables' => $tables, 'accounting_payments' => $payments, 'blockers' => ['Synthetic draft without human confirmation']];
        $manager->close();
        $manager->getConnection()->close();

        return [$service, $period, $actor, $payload];
    }
}
