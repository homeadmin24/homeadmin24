<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Hga\CentShare;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Weg;
use App\Repository\HeizWasserkostenRepository;
use App\Repository\KostenkontoRepository;
use App\Repository\RechnungRepository;
use App\Repository\SystemConfigRepository;
use App\Repository\UmlageschluesselRepository;
use App\Repository\WegEinheitRepository;
use App\Repository\WegEinheitVorauszahlungRepository;
use App\Repository\WegKontostandRepository;
use App\Repository\WegWirtschaftsplanConfigRepository;
use App\Repository\ZahlungRepository;
use App\Security\WegMembershipAccess;
use App\Service\Hga\Calculation\BalanceCalculationService;
use App\Service\Hga\Calculation\CostCalculationService;
use App\Service\Hga\Calculation\DistributionService;
use App\Service\Hga\Calculation\ExternalCostService;
use App\Service\Hga\Calculation\KontostandCalculationService;
use App\Service\Hga\Calculation\PaymentCalculationService;
use App\Service\Hga\Calculation\TaxCalculationService;
use App\Service\Hga\Configuration\HgaConfiguration;
use App\Service\Hga\HgaService;
use App\Service\SystemConfigService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\AbstractManagerRegistry;
use Psr\Log\NullLogger;

/** Builds the complete annual reports from an immutable Accounting input version, exact to the cent. */
final readonly class CanonicalHgaReportService
{
    public function __construct(private WegMembershipAccess $access, private string $projectDir)
    {
    }

    /**
     * @param string $reportType 'eigentuemer' counts by payment date, 'mieter' by assigned year
     *
     * @return array<string, mixed>
     */
    public function generate(AccountingHgaInputSnapshot $snapshot, string $reportType = 'eigentuemer'): array
    {
        if (!\in_array($reportType, ['eigentuemer', 'mieter'], true)) {
            throw new \InvalidArgumentException('Unknown report type.');
        }
        $this->access->assertAllowed($snapshot->getPeriod()->getWeg(), AccountingPermission::Read);
        $snapshot->assertIntegrity();
        if ('hga-input-v1' !== $snapshot->getSchemaVersion()) {
            throw new \DomainException('Unsupported HGA input schema version.');
        }
        $payload = $snapshot->getPayload();
        $wegId = $snapshot->getPeriod()->getWeg()->getId();
        $year = (int) $snapshot->getPeriod()->getStartDate()->format('Y');
        if (($payload['weg_id'] ?? null) !== $wegId || ($payload['year'] ?? null) !== $year) {
            throw new \DomainException('Snapshot WEG and year must match its accounting period.');
        }
        if ($snapshot->getPeriod()->getStartDate()->format('Y-m-d') !== $year . '-01-01' || $snapshot->getPeriod()->getEndDate()->format('Y-m-d') !== $year . '-12-31') {
            throw new \DomainException('The annual HGA replay requires a complete calendar-year accounting period.');
        }
        $manager = $this->projection($payload, (int) $wegId);
        try {
            $registry = new class($manager) extends AbstractManagerRegistry {
                public function __construct(private EntityManager $manager)
                {
                    parent::__construct('hga_snapshot', ['default' => 'connection'], ['default' => 'manager'], 'default', 'default');
                }

                protected function getService(string $name): object
                {
                    return 'connection' === $name ? $this->manager->getConnection() : $this->manager;
                }

                protected function resetService(string $name): void
                {
                    throw new \LogicException('Snapshot projections cannot be reset to a live connection.');
                }
            };
            $payments = new ZahlungRepository($registry);
            $accounts = new KostenkontoRepository($registry);
            $distribution = new DistributionService(new WegEinheitRepository($registry), $manager);
            $config = new HgaConfiguration(new WegEinheitVorauszahlungRepository($registry), $accounts, new SystemConfigService(new SystemConfigRepository($registry), new NullLogger()), new WegWirtschaftsplanConfigRepository($registry));
            $external = new ExternalCostService(new HeizWasserkostenRepository($registry));
            $service = new HgaService(new CostCalculationService($payments, $distribution), new PaymentCalculationService($payments, new RechnungRepository($registry), $config), new TaxCalculationService($payments, $config, $distribution, $external), $external, new BalanceCalculationService(), $distribution, new KontostandCalculationService(new WegKontostandRepository($registry), $payments), $config, new UmlageschluesselRepository($registry), $accounts, new NullLogger());
            $reports = [];
            $units = [];
            foreach ((new WegEinheitRepository($registry))->findBy(['weg' => $wegId], ['nummer' => 'ASC']) as $unit) {
                $report = $service->generateReportData($unit, $year, $reportType);
                $report['calculation_date'] = $snapshot->getCreatedAt();
                $reports[$unit->getNummer()] = $report;
                $units[$unit->getNummer()] = $unit;
            }
            $weg = $manager->find(Weg::class, $wegId) ?? throw new \DomainException('Exactly the snapshot WEG must be present.');
            $calculator = new ExactHgaReportCalculator(new HgaDistributionRatio($distribution), new CentShare());
            $reports = $calculator->calculate($reports, $units, $payments->getPaymentsByWegAndYear($weg, $year), $year);

            return ['reports' => $reports, 'provenance' => ['input_snapshot_sha256' => $snapshot->getSha256(), 'input_snapshot_id' => $snapshot->getId(), 'weg_id' => $wegId, 'year' => $year, 'source' => 'accounting_input_snapshot_and_entries', 'calculation_contract' => 'exact_cents_rounded_once_v1', 'release_ready' => false, 'blockers' => $payload['blockers'] ?? [], 'payment_count' => \count($payload['accounting_payments'] ?? []), 'live_database_reads_during_projection' => 0]];
        } finally {
            $manager->close();
            $manager->getConnection()->close();
        }
    }

    /** @param array<string, mixed> $payload */
    private function projection(array $payload, int $wegId): EntityManager
    {
        $tables = $payload['tables'] ?? null;
        $payments = $payload['accounting_payments'] ?? null;
        if (!\is_array($tables) || !\is_array($payments) || isset($tables['zahlung'])) {
            throw new \DomainException('Canonical payment rows are required; legacy payment amount fallback is forbidden.');
        }
        $allowed = ['weg', 'weg_einheit', 'weg_einheit_vorauszahlung', 'weg_kontostand', 'heiz_wasserkosten', 'rechnung', 'kostenkonto', 'zahlungskategorie', 'umlageschluessel', 'umlageschluessel_einheit', 'weg_wirtschaftsplan_config', 'dienstleister', 'dokument', 'system_config', 'legacy_weg_assignment'];
        if (array_diff(array_keys($tables), $allowed)) {
            throw new \DomainException('Unsupported HGA snapshot table.');
        }
        if (1 !== \count($tables['weg'] ?? []) || (int) $tables['weg'][0]['id'] !== $wegId) {
            throw new \DomainException('Exactly the snapshot WEG must be present.');
        }
        if ([] === ($tables['weg_einheit'] ?? [])) {
            throw new \DomainException('An annual HGA requires the WEG units in its snapshot.');
        }
        $configuration = ORMSetup::createAttributeMetadataConfig([$this->projectDir . '/src/Entity'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $manager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $configuration);
        try {
            (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
            $connection = $manager->getConnection();
            foreach ($tables as $table => $rows) {
                if (!\is_array($rows)) {
                    throw new \DomainException('Snapshot table rows must be arrays.');
                }
                foreach ($rows as $row) {
                    if (isset($row['weg_id']) && (int) $row['weg_id'] !== $wegId) {
                        throw new \DomainException('Foreign WEG row in HGA snapshot.');
                    }
                    $connection->insert($table, $row);
                }
            }
            $assignments = [];
            foreach ($tables['legacy_weg_assignment'] ?? [] as $assignment) {
                if ('zahlung' === $assignment['source_type']) {
                    $assignments[(int) $assignment['source_id']] = true;
                }
            }
            $seen = [];
            $seenEntries = [];
            foreach ($payments as $payment) {
                $row = $payment['metadata'] ?? null;
                $amount = $payment['amount_minor_units'] ?? null;
                if (!\is_array($row) || isset($row['betrag']) || !\is_int($amount) || !isset($row['id']) || isset($seen[$row['id']])) {
                    throw new \DomainException('Unique canonical payment identities and integer amounts are required.');
                }
                if (!isset($payment['entry_id'], $payment['entry_revision'], $payment['source_sha256'])) {
                    throw new \DomainException('Canonical entry provenance is required for every payment.');
                }
                $entryId = $payment['entry_id'];
                if (!\is_int($payment['entry_revision']) || $payment['entry_revision'] <= 0 || !\is_string($payment['source_sha256']) || 1 !== preg_match('/^[a-f0-9]{64}$/D', $payment['source_sha256'])) {
                    throw new \DomainException('Canonical source hash and positive entry revision are required.');
                }
                if (!\is_int($entryId) || $entryId <= 0 || isset($seenEntries[$entryId]) || !isset($assignments[(int) $row['id']])) {
                    throw new \DomainException('Each payment requires a unique canonical entry and an explicit WEG assignment.');
                }
                if (!\in_array($payment['review_status'] ?? null, ['proposed', 'confirmed'], true)) {
                    throw new \DomainException('Rejected entries cannot enter an HGA draft.');
                }
                $seenEntries[$entryId] = true;
                $basis = $payment['amount_basis'] ?? null;
                $money = Money::fromMinorUnits($amount);
                $row['betrag'] = match ($basis) {
                    'bank_movement' => $money->toCanonical(),
                    'cost_from_bank_movement' => $money->negated()->toCanonical(),
                    default => throw new \DomainException('Explicit canonical amount sign basis is required.'),
                };
                $seen[$row['id']] = true;
                $connection->insert('zahlung', $row);
            }

            if ([] !== $connection->fetchAllAssociative('PRAGMA foreign_key_check')) {
                throw new \DomainException('HGA snapshot rows reference missing input records.');
            }

            return $manager;
        } catch (\Throwable $error) {
            $manager->close();
            $manager->getConnection()->close();
            throw $error;
        }
    }
}
