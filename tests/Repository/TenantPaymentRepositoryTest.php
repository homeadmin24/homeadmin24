<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\AiQueryResponse;
use App\Entity\AiQueryResponseWeg;
use App\Entity\Dienstleister;
use App\Entity\Dokument;
use App\Entity\Kostenkonto;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Entity\WegWirtschaftsplanConfig;
use App\Entity\Zahlung;
use App\Entity\Zahlungskategorie;
use App\Repository\AiQueryResponseRepository;
use App\Repository\KostenkontoRepository;
use App\Repository\RechnungRepository;
use App\Repository\WegEinheitVorauszahlungRepository;
use App\Repository\WegWirtschaftsplanConfigRepository;
use App\Repository\ZahlungRepository;
use App\Service\AiQueryService;
use App\Service\Hga\Configuration\HgaConfiguration;
use App\Service\SystemConfigService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class TenantPaymentRepositoryTest extends TestCase
{
    public function testSameDatedPaymentsStayInsideAssignedWegAcrossListsAndTotals(): void
    {
        $config = ORMSetup::createAttributeMetadataConfig([\dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $manager = new EntityManager($connection, $config);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);
        (new SchemaTool($manager))->createSchema([
            $manager->getClassMetadata(Weg::class),
            $manager->getClassMetadata(WegEinheit::class),
            $manager->getClassMetadata(Zahlung::class),
            $manager->getClassMetadata(LegacyWegAssignment::class),
            $manager->getClassMetadata(Kostenkonto::class),
            $manager->getClassMetadata(Zahlungskategorie::class),
            $manager->getClassMetadata(Rechnung::class),
            $manager->getClassMetadata(Dokument::class),
            $manager->getClassMetadata(Dienstleister::class),
            $manager->getClassMetadata(WegWirtschaftsplanConfig::class),
            $manager->getClassMetadata(AiQueryResponse::class),
            $manager->getClassMetadata(AiQueryResponseWeg::class),
        ]);

        $firstWeg = (new Weg())->setBezeichnung('Synthetic A')->setAdresse('A');
        $secondWeg = (new Weg())->setBezeichnung('Synthetic B')->setAdresse('B');
        $supplier = (new Dienstleister())->setBezeichnung('Synthetic supplier');
        $manager->persist($supplier);
        $manager->persist($firstWeg);
        $manager->persist($secondWeg);
        $manager->flush();
        $firstAiResponse = (new AiQueryResponse())->setQuery('Same question')->setContext([])->setProvider('claude')->setResponse('Answer A')->setResponseTime(0.1)->setUserRating('good')->setWeg($firstWeg);
        $secondAiResponse = (new AiQueryResponse())->setQuery('Same question')->setContext([])->setProvider('claude')->setResponse('Answer B')->setResponseTime(0.1)->setUserRating('good')->setWeg($secondWeg);
        $legacyAiResponse = (new AiQueryResponse())->setQuery('Legacy question')->setContext([])->setProvider('claude')->setResponse('Legacy answer')->setResponseTime(0.1)->setUserRating('good');
        foreach ([$firstAiResponse, $secondAiResponse, $legacyAiResponse] as $response) {
            $manager->persist($response);
        }
        $manager->flush();
        $aiResponses = new AiQueryResponseRepository($registry);
        self::assertSame([$firstAiResponse->getId()], array_map(static fn (AiQueryResponse $response): ?int => $response->getId(), $aiResponses->getGoodClaudeExamplesForWeg($firstWeg->getId())));
        self::assertSame([$secondAiResponse->getId()], array_map(static fn (AiQueryResponse $response): ?int => $response->getId(), $aiResponses->getGoodClaudeExamplesForWeg($secondWeg->getId())));
        self::assertSame($firstAiResponse->getId(), $aiResponses->findForWeg((int) $firstAiResponse->getId(), $firstWeg)?->getId());
        self::assertNull($aiResponses->findForWeg((int) $secondAiResponse->getId(), $firstWeg));
        self::assertNull($aiResponses->findForWeg((int) $legacyAiResponse->getId(), $firstWeg));
        $firstUnit = $this->unit($firstWeg);
        $secondUnit = $this->unit($secondWeg);
        $manager->persist($firstUnit);
        $manager->persist($secondUnit);
        $manager->flush();

        $first = $this->payment('100.00')->setDienstleister($supplier)->setEigentuemer($firstUnit);
        $second = $this->payment('100.00')->setDienstleister($supplier)->setEigentuemer($secondUnit);
        $unassigned = $this->payment('300.00');
        foreach ([$first, $second, $unassigned] as $payment) {
            $manager->persist($payment);
        }
        $manager->flush();
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $first->getId(), $firstWeg));
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $second->getId(), $secondWeg));
        $manager->flush();

        $payments = new ZahlungRepository($registry);

        self::assertSame([$first->getId()], array_map(static fn (Zahlung $row): ?int => $row->getId(), $payments->getPaymentsByWegAndYear($firstWeg, 2025)));
        self::assertSame([$second->getId()], array_map(static fn (Zahlung $row): ?int => $row->getId(), $payments->getPaymentsByPaymentDateYear($secondWeg, 2025)));
        self::assertSame(['income' => 100.0, 'expense' => 0.0, 'reserve_transfer' => 0.0], $payments->getPaymentTotalsByDateYear($firstWeg, 2025));
        self::assertSame(['income' => 100.0, 'expense' => 0.0, 'reserve_transfer' => 0.0], $payments->getPaymentTotalsByDateYear($secondWeg, 2025));
        self::assertSame($unassigned->getId(), $payments->findUnassignedByDateAndAmount(new \DateTime('2025-06-01'), '300.00')?->getId());
        self::assertNull($payments->findUnassignedByDateAndAmount(new \DateTime('2025-06-01'), '100.00'));
        self::assertSame(100.0, $payments->getVermoegenPaymentSummary($firstWeg, 2025)['hausgeld_income']);
        self::assertSame(100.0, $payments->getVermoegenPaymentSummary($secondWeg, 2025)['hausgeld_income']);
        $startDate = new \DateTime('2025-01-01');
        $endDate = new \DateTime('2025-12-31');
        self::assertSame([$first->getId()], array_map(static fn (Zahlung $row): ?int => $row->getId(), $payments->findByWegAndDateRange($firstWeg, $startDate, $endDate)));
        self::assertSame([$second->getId()], array_map(static fn (Zahlung $row): ?int => $row->getId(), $payments->getOwnerPaymentsByPaymentDateRange($secondUnit, $startDate, $endDate)));

        $heating = (new Kostenkonto())->setNummer('4000')->setBezeichnung('Synthetic heating');
        $manager->persist($heating);
        $expenseA = $this->payment('-50.00')->setDienstleister($supplier)->setEigentuemer($firstUnit)->setKostenkonto($heating);
        $expenseB = $this->payment('-50.00')->setDienstleister($supplier)->setEigentuemer($secondUnit)->setKostenkonto($heating);
        $manager->persist($expenseA);
        $manager->persist($expenseB);
        $manager->flush();
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $expenseA->getId(), $firstWeg));
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $expenseB->getId(), $secondWeg));
        $manager->flush();
        $aiContext = (new \ReflectionClass(AiQueryService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AiQueryService::class, 'zahlungRepository'))->setValue($aiContext, $payments);
        $allCosts = new \ReflectionMethod(AiQueryService::class, 'getAllCostsByYear');
        $firstWegCosts = $allCosts->invoke($aiContext, 2025, $firstWeg);
        $secondWegCosts = $allCosts->invoke($aiContext, 2025, $secondWeg);
        self::assertSame(50.0, $firstWegCosts['grand_total']);
        self::assertSame(50.0, $secondWegCosts['grand_total']);
        $categoryPayments = new \ReflectionMethod(AiQueryService::class, 'getPaymentsByKostenkontoNummern');
        self::assertSame(1, $categoryPayments->invoke($aiContext, ['4000'], 2025, $firstWeg)['count']);
        self::assertSame(1, $categoryPayments->invoke($aiContext, ['4000'], 2025, $secondWeg)['count']);
        (new \ReflectionProperty(AiQueryService::class, 'wegEinheitRepository'))->setValue($aiContext, new \App\Repository\WegEinheitRepository($registry));
        $ownerSearch = new \ReflectionMethod(AiQueryService::class, 'findEinheitByOwnerName');
        self::assertSame($firstUnit->getId(), $ownerSearch->invoke($aiContext, 'Synthetic owner', $firstWeg)?->getId());
        self::assertSame($secondUnit->getId(), $ownerSearch->invoke($aiContext, 'Synthetic owner', $secondWeg)?->getId());
        $ownerPayments = new \ReflectionMethod(AiQueryService::class, 'getOwnerPayments');
        self::assertSame(50.0, $ownerPayments->invoke($aiContext, $secondUnit->getId(), 2025, $secondWeg)['total']);

        $firstInvoice = (new Rechnung())->setBetragMitSteuern('100.00')->setAusstehend(true)->setDienstleister($supplier);
        $secondInvoice = (new Rechnung())->setBetragMitSteuern('100.00')->setAusstehend(true)->setDienstleister($supplier);
        $crossTenantInvoice = (new Rechnung())->setBetragMitSteuern('100.00')->setAusstehend(true)->setDienstleister($supplier);
        $unlinkedInvoice = (new Rechnung())->setBetragMitSteuern('100.00')->setAusstehend(true)->setDienstleister($supplier);
        $manager->persist($firstInvoice);
        $manager->persist($secondInvoice);
        $manager->persist($crossTenantInvoice);
        $manager->persist($unlinkedInvoice);
        $manager->flush();
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Rechnung, $firstInvoice->getId(), $firstWeg));
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Rechnung, $secondInvoice->getId(), $secondWeg));
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Rechnung, $crossTenantInvoice->getId(), $firstWeg));
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Rechnung, $unlinkedInvoice->getId(), $firstWeg));
        $first->setRechnung($firstInvoice);
        $second->setRechnung($secondInvoice);
        $crossTenantPayment = $this->payment('100.00')->setEigentuemer($secondUnit)->setRechnung($crossTenantInvoice);
        $manager->persist($crossTenantPayment);
        $manager->flush();
        $manager->persist(new LegacyWegAssignment(LegacyWegSource::Zahlung, $crossTenantPayment->getId(), $secondWeg));
        $manager->flush();

        $invoices = new RechnungRepository($registry);
        $firstRows = $invoices->getInvoiceStatusRowsForWegYear($firstWeg->getId());
        $secondRows = $invoices->getInvoiceStatusRowsForWegYear($secondWeg->getId());
        self::assertSame([$firstInvoice->getId()], array_column($firstRows, 'id'));
        self::assertSame([$secondInvoice->getId()], array_column($secondRows, 'id'));
        self::assertSame('2025-06-01', $firstRows[0]['paymentDate']);

        $manager->persist(new WegWirtschaftsplanConfig($firstWeg, 2025, ['planned_income' => ['owner' => 'A']]));
        $manager->persist(new WegWirtschaftsplanConfig($secondWeg, 2025, ['planned_income' => ['owner' => 'B']]));
        $manager->flush();
        $plans = new HgaConfiguration(
            $this->createMock(WegEinheitVorauszahlungRepository::class),
            $this->createMock(KostenkontoRepository::class),
            $this->createMock(SystemConfigService::class),
            new WegWirtschaftsplanConfigRepository($registry),
        );
        self::assertSame(['owner' => 'A'], $plans->getWirtschaftsplanData($firstWeg, 2025)['planned_income']);
        self::assertSame(['owner' => 'B'], $plans->getWirtschaftsplanData($secondWeg, 2025)['planned_income']);
        $manager->close();
    }

    private function payment(string $amount): Zahlung
    {
        return (new Zahlung())
            ->setDatum(new \DateTime('2025-06-01'))
            ->setBezeichnung('Identical booking')
            ->setBetrag($amount);
    }

    private function unit(Weg $weg): WegEinheit
    {
        return (new WegEinheit())
            ->setWeg($weg)
            ->setNummer('0001')
            ->setBezeichnung('Identical synthetic unit')
            ->setHauptwohneinheit(true)
            ->setMiteigentuemer('Synthetic owner')
            ->setMiteigentumsanteile('100');
    }
}
