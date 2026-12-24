<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Hga\CentShare;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\Ratio;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\KategorisierungsTyp;
use App\Entity\WegEinheit;
use App\Entity\Zahlung;
use App\Repository\Accounting\BankTransactionRepository;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Security\WegMembershipAccess;
use App\Service\Hga\Calculation\DistributionService;
use Doctrine\ORM\EntityManagerInterface;

/** Cash-date cost projection. Amounts come exclusively from AccountingEntry. */
final readonly class CanonicalHgaCostReader
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacySourceMappingRepository $mappings,
        private LegacyWegAssignmentRepository $assignments,
        private BankTransactionRepository $transactions,
        private WegMembershipAccess $access,
        private DistributionService $distribution,
        private CentShare $shares,
    ) {
    }

    /** @return array<string, mixed> */
    public function read(AccountingPeriod $period, bool $includeProposed = false): array
    {
        $weg = $period->getWeg();
        $this->access->assertAllowed($weg, AccountingPermission::Read);
        $groups = [];
        $seen = [];
        foreach ($this->mappings->findBy(['weg' => $weg], ['id' => 'ASC']) as $mapping) {
            if (LegacyWegSource::Zahlung !== $mapping->getSourceType() || LegacyAccountingTargetRole::PaymentOrigin !== $mapping->getTargetRole()) {
                continue;
            }
            $entry = $mapping->getEntry();
            if ($entry->getPeriod()->getId() !== $period->getId()) {
                continue;
            }
            $snapshot = $entry->snapshot();
            if (\App\Accounting\Value\AccountingEntryType::Expense !== $entry->getEntryType() || \App\Accounting\Value\AccountingCategory::OperatingCost !== $entry->getCategory()) {
                continue;
            }
            if (ReviewStatus::Confirmed->value !== $snapshot['review_status'] && !($includeProposed && ReviewStatus::Proposed->value === $snapshot['review_status'])) {
                throw new \DomainException('Every included entry must be confirmed, or explicitly requested as a proposed draft.');
            }
            if (isset($seen[$entry->getId()])) {
                throw new \DomainException('Multiple payment origins require an explicit allocation before cost projection.');
            }
            $seen[$entry->getId()] = true;
            $payment = $this->entityManager->find(Zahlung::class, $mapping->getSourceId());
            if (!$payment instanceof Zahlung || $payment->isSimulation()) {
                throw new \DomainException('Mapped payment is unavailable or simulated.');
            }
            $assignment = $this->assignments->forSource(LegacyWegSource::Zahlung, $mapping->getSourceId());
            if ($assignment?->getWeg()->getId() !== $weg->getId()) {
                throw new \DomainException('Explicit payment assignment is missing.');
            }
            $invoiceId = $payment->getRechnung()?->getId();
            $invoiceWeg = null === $invoiceId ? null : $this->assignments->forSource(LegacyWegSource::Rechnung, $invoiceId)?->getWeg()->getId();
            $transactionIds = array_map(static fn ($transaction): ?int => $transaction->getId(), $this->transactions->findBy(['legacyPayment' => $payment]));
            sort($transactionIds, \SORT_NUMERIC);
            $hash = LegacyBackfillSourceFingerprint::payment($payment, $payment->getEigentuemer()?->getWeg()?->getId(), $invoiceWeg, $transactionIds);
            if (!hash_equals($mapping->getSourceVersion(), $hash)) {
                throw new \DomainException('Mapped source changed after backfill.');
            }
            $date = $entry->getBookingDate();
            if ($date < $period->getStartDate() || $date > $period->getEndDate()) {
                continue;
            }
            $account = $payment->getKostenkonto();
            if (null === $account || !$account->isActive() || !\in_array($account->getKategorisierungsTyp(), [KategorisierungsTyp::UMLAGEFAEHIG_HEIZUNG, KategorisierungsTyp::UMLAGEFAEHIG_SONSTIGE, KategorisierungsTyp::NICHT_UMLAGEFAEHIG, KategorisierungsTyp::RUECKLAGENZUFUEHRUNG], true)) {
                continue;
            }
            $key = $account->getUmlageschluessel()?->getSchluessel() ?? '05*';
            if ('01*' === $key) {
                continue;
            }
            $number = $account->getNummer();
            $groups[$number] ??= ['account' => $number, 'description' => $account->getBezeichnung(), 'key' => $key, 'total_minor_units' => 0, 'fixed' => [], 'entry_ids' => [], 'source_ids' => [], 'proposed_entry_ids' => []];
            $amount = $entry->getAmount()->minorUnits();
            $groups[$number]['total_minor_units'] = Money::fromMinorUnits($groups[$number]['total_minor_units'])->plus(Money::fromMinorUnits($amount))->minorUnits();
            $ownerId = $payment->getEigentuemer()?->getId();
            if ('04*' === $key && null === $ownerId) {
                throw new \DomainException('Fixed cost requires a unit.');
            }
            $groups[$number]['fixed'][$ownerId ?? 0] = ($groups[$number]['fixed'][$ownerId ?? 0] ?? 0) + $amount;
            $groups[$number]['entry_ids'][] = $entry->getId();
            $groups[$number]['source_ids'][] = $payment->getId();
            if (ReviewStatus::Proposed->value === $snapshot['review_status']) {
                $groups[$number]['proposed_entry_ids'][] = $entry->getId();
            }
        }
        ksort($groups);
        $units = [];
        foreach ($weg->getEinheiten() as $unit) {
            foreach ($groups as $number => $group) {
                $ratio = $this->ratio($unit, $group['key'], $weg->getEinheiten()->count());
                $share = '04*' === $group['key'] ? Money::fromMinorUnits($group['fixed'][$unit->getId()] ?? 0) : $this->shares->calculate(Money::fromMinorUnits($group['total_minor_units']), $ratio);
                $units[$unit->getNummer()][$number] = ['share_minor_units' => $share->minorUnits(), 'ratio' => $ratio->jsonSerialize()];
            }
        }
        foreach ($groups as $number => &$group) {
            $group['rounding_residual_minor_units'] = $group['total_minor_units'] - array_sum(array_map(static fn (array $rows): int => $rows[$number]['share_minor_units'], $units));
            unset($group['fixed']);
        }
        unset($group);

        return ['release_ready' => false, 'blockers' => ['Full HGA projection and period completeness validation remain pending.', 'External costs, advances, payment and asset statements are outside this projection.'], 'period_id' => $period->getId(), 'weg_id' => $weg->getId(), 'include_proposed' => $includeProposed, 'scope' => 'cash_date_cost_positions_only', 'groups' => $groups, 'units' => $units];
    }

    private function ratio(WegEinheit $unit, string $key, int $unitCount): Ratio
    {
        $value = match ($key) {
            '02*' => $this->distribution->getDistributionShare($unit, $key) ?? '0/1',
            '03*' => '1/' . $unitCount,
            '04*' => '0/1',
            '05*' => $unit->getMiteigentumsanteile(),
            '06*' => $unit->getHebeanlage() ?: '0/1',
            default => throw new \DomainException('Unsupported distribution key.'),
        };
        if (!\is_string($value) || !preg_match('/^(\d+)(?:\/(\d+))?$/D', $value, $parts)) {
            throw new \DomainException('An exact rational distribution basis is required.');
        }

        return Ratio::fromIntegers((int) $parts[1], isset($parts[2]) ? (int) $parts[2] : ('05*' === $key ? 1000 : 1));
    }
}
