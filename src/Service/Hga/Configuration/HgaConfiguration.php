<?php

declare(strict_types=1);

namespace App\Service\Hga\Configuration;

use App\Entity\Weg;
use App\Entity\WegEinheit;
use App\Repository\KostenkontoRepository;
use App\Repository\WegEinheitVorauszahlungRepository;
use App\Repository\WegWirtschaftsplanConfigRepository;
use App\Service\Hga\ConfigurationInterface;
use App\Service\SystemConfigService;

/**
 * HGA configuration implementation.
 *
 * Provides centralized configuration access for HGA operations
 * using system_config values.
 */
class HgaConfiguration implements ConfigurationInterface
{
    public function __construct(
        private WegEinheitVorauszahlungRepository $vorauszahlungRepository,
        private KostenkontoRepository $kostenkontoRepository,
        private SystemConfigService $systemConfigService,
        private WegWirtschaftsplanConfigRepository $wirtschaftsplanConfigRepository,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function getMonthlyAmount(WegEinheit $einheit, int $year): ?float
    {
        return $this->vorauszahlungRepository->getMonthlyAmount($einheit, $year);
    }

    /**
     * {@inheritdoc}
     */
    public function getYearlyAdvancePayment(WegEinheit $einheit, int $year): ?float
    {
        $monthlyAmount = $this->getMonthlyAmount($einheit, $year);

        return $monthlyAmount ? $monthlyAmount * 12 : null;
    }

    /**
     * {@inheritdoc}
     */
    public function getTaxDeductibleAccounts(): array
    {
        return $this->kostenkontoRepository->getTaxDeductibleAccountNumbers();
    }

    /**
     * {@inheritdoc}
     */
    public function isTaxDeductibleAccount(string $accountNumber): bool
    {
        return $this->kostenkontoRepository->isAccountTaxDeductible($accountNumber);
    }

    /**
     * {@inheritdoc}
     */
    public function getSectionHeaders(Weg $weg): array
    {
        return $this->systemConfigService->getArray('hga.weg.' . $this->wegId($weg) . '.section_headers', []);
    }

    /**
     * {@inheritdoc}
     */
    public function getStandardTexts(Weg $weg): array
    {
        return $this->systemConfigService->getArray('hga.weg.' . $this->wegId($weg) . '.standard_texts', []);
    }

    /**
     * {@inheritdoc}
     */
    public function getWirtschaftsplanData(Weg $weg, int $year): array
    {
        $this->wegId($weg);
        $config = $this->wirtschaftsplanConfigRepository->findOneBy(['weg' => $weg, 'year' => $year]);

        if ($config) {
            $data = $config->getData();

            return [
                'bank_balances' => $data['bank_balances'] ?? [],
                'planned_expenses' => [
                    'umlagefaehig' => $data['planned_expenses']['umlagefaehig'] ?? [],
                    'nicht_umlagefaehig' => $data['planned_expenses']['nicht_umlagefaehig'] ?? [],
                ],
                'planned_income' => $data['planned_income'] ?? [],
                'balance_overrides' => $data['balance_overrides'] ?? [],
            ];
        }

        throw new \DomainException('Explicit WEG economic plan required for report generation');
    }

    private function wegId(Weg $weg): int
    {
        return $weg->getId() ?? throw new \InvalidArgumentException('Persisted WEG required for HGA configuration');
    }
}
