<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Accounting\Comparison\LegacyCanonicalBankMovementComparator;
use App\Accounting\Comparison\LegacyCanonicalInvoiceAmountComparator;
use App\Accounting\Comparison\LegacyCanonicalSourceComparator;
use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\AccountingPeriodReadiness;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\SettlementAllocationStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\LegacySourceMapping;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Decides from stored data alone whether a period is complete. Anything unknown is a blocker.
 * Callers are responsible for the WEG access check.
 */
final readonly class CanonicalAccountingPeriodReadiness implements AccountingPeriodReadiness
{
    /** Rejections that only say that a row belongs to another period. */
    private const array NOT_THIS_PERIOD = ['period_mismatch'];

    /** Allocations are checked for every bank transaction below, and an entry may lie in another period. */
    private const array BANK_LINK_CODES = ['bank_transaction_missing', 'tenant_mismatch', 'payment_link_mismatch', 'bank_amount_mismatch', 'bank_date_mismatch'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacyPeriodSourceReader $sources,
        private LegacyBackfillPreviewPlanner $planner,
        private EntryEvidenceCheck $evidence,
    ) {
    }

    public function blockers(AccountingPeriod $period): array
    {
        return [
            ...$this->entryBlockers($period),
            ...$this->legacySourceBlockers($period),
            ...$this->bankBlockers($period),
        ];
    }

    /** @return list<string> */
    private function entryBlockers(AccountingPeriod $period): array
    {
        $entries = $this->entityManager->getRepository(AccountingEntry::class)->findBy(['period' => $period], ['id' => 'ASC']);
        $confirmed = $proposed = [];
        foreach ($entries as $entry) {
            if ($entry->getReviewStatus()->isAuthoritative()) {
                $confirmed[(int) $entry->getId()] = $entry;
            } elseif (ReviewStatus::Proposed === $entry->getReviewStatus()) {
                $proposed[] = (int) $entry->getId();
            }
        }

        $proven = $this->evidence->proven(array_values($confirmed));
        $withoutAmount = array_filter(array_keys($confirmed), static fn (int $id): bool => !isset($proven[$id][AccountingEntryField::Amount->value]));
        $withoutDate = array_filter(array_keys($confirmed), static fn (int $id): bool => !isset($proven[$id][AccountingEntryField::BookingDate->value]));

        return array_values(array_filter([
            [] === $confirmed ? 'Es gibt noch keine bestätigte Buchung in dieser Periode.' : null,
            $this->describe('Buchungen noch nicht geprüft', $proposed),
            $this->describe('Buchungen ohne Nachweis für den Betrag', $withoutAmount),
            $this->describe('Buchungen ohne Nachweis für das Buchungsdatum', $withoutDate),
        ]));
    }

    /** @return list<string> */
    private function legacySourceBlockers(AccountingPeriod $period): array
    {
        $weg = $period->getWeg();
        $plan = $this->planner->build($weg, $period, hash('sha256', self::class), [...$this->sources->invoices($weg), ...$this->sources->payments($weg, $period)]);
        $mappings = $this->entityManager->getRepository(LegacySourceMapping::class)->findBy(['weg' => $weg]);
        $links = $this->entityManager->getRepository(AccountingEntryInvoiceLink::class)->findBy(['weg' => $weg]);
        $transactionIds = array_filter(array_column($plan['rows'], 'settlement_candidate_id'));
        $transactions = [] === $transactionIds ? [] : $this->entityManager->getRepository(BankTransaction::class)->findBy(['id' => array_values($transactionIds)]);

        $problems = ['unusable' => [], 'missing' => [], 'changed' => [], 'unconfirmed' => [], 'amount' => [], 'bank' => [], 'gone' => []];
        $versions = $accepted = [];
        foreach ($plan['rows'] as $row) {
            if ('rejected' === $row['decision'] && !\in_array($row['reason'], self::NOT_THIS_PERIOD, true)) {
                $problems['unusable'][] = $this->source($row);
            } elseif ('accepted' === $row['decision'] && 'payment' === $row['source_type']) {
                $versions[$row['source_id']] = $row['source_sha256'];
            }
            if ('accepted' === $row['decision']) {
                $accepted['payment' === $row['source_type'] ? 'zahlung' : 'rechnung'][$row['source_id']] = true;
            }
        }
        foreach ((new LegacyCanonicalSourceComparator())->compare($period, $plan, $mappings)['differences'] as $difference) {
            $problems['source_changed' === $difference['code'] ? 'changed' : 'missing'][] = $this->source($difference);
        }
        $origins = [];
        foreach ($mappings as $mapping) {
            $entry = $mapping->getEntry();
            if ($entry->getPeriod()->getId() === $period->getId() && \in_array($entry->getReviewStatus(), [ReviewStatus::Proposed, ReviewStatus::Confirmed], true)) {
                $origins[(int) $entry->getId()][$mapping->getSourceType()->value][$mapping->getSourceId()] = true;
            }
        }
        foreach ($origins as $entryId => $types) {
            // An entry made from a payment also carries the invoice, but only the payment justifies it.
            $type = isset($types['zahlung']) ? 'zahlung' : 'rechnung';
            if ([] === array_intersect_key($types[$type], $accepted[$type] ?? [])) {
                $problems['gone'][] = $entryId;
            }
        }
        // The invoice comparison checks the entry itself; payments need the same check here.
        foreach ($mappings as $mapping) {
            if (LegacyWegSource::Zahlung === $mapping->getSourceType()
                && ($versions[$mapping->getSourceId()] ?? null) === $mapping->getSourceVersion()
                && !$mapping->getEntry()->getReviewStatus()->isAuthoritative()) {
                $problems['unconfirmed'][] = 'Zahlung ' . $mapping->getSourceId();
            }
        }
        foreach ((new LegacyCanonicalInvoiceAmountComparator())->compare($period, $plan, $links)['differences'] as $difference) {
            $problems['entry_not_confirmed' === $difference['code'] ? 'unconfirmed' : 'amount'][] = $this->source($difference);
        }
        foreach ((new LegacyCanonicalBankMovementComparator())->compare($period, $plan, $transactions, [])['differences'] as $difference) {
            if (\in_array($difference['code'], self::BANK_LINK_CODES, true)) {
                $problems['bank'][] = $this->source($difference);
            }
        }

        $unassignedPayments = $this->sources->unassignedCount(LegacyWegSource::Zahlung, $period);
        $unassignedInvoices = $this->sources->unassignedCount(LegacyWegSource::Rechnung, $period);

        return array_values(array_filter([
            $unassignedPayments > 0 ? \sprintf('Zahlungen aus diesem Zeitraum ohne WEG-Zuordnung: %d', $unassignedPayments) : null,
            $unassignedInvoices > 0 ? \sprintf('Rechnungen aus diesem Zeitraum ohne WEG-Zuordnung: %d', $unassignedInvoices) : null,
            $this->describe('Zuordnung, Datum oder Betrag unklar', $problems['unusable']),
            $this->describe('Noch nicht als Buchung übernommen', $problems['missing']),
            $this->describe('Nach der Übernahme geändert', $problems['changed']),
            $this->describe('Buchungen, deren Zahlung oder Rechnung nicht mehr zu dieser Periode gehört', $problems['gone']),
            $this->describe('Zugehörige Buchung nicht bestätigt', $problems['unconfirmed']),
            $this->describe('Rechnungsbetrag nicht vollständig durch Buchungen gedeckt', $problems['amount']),
            $this->describe('Zahlung stimmt nicht mit dem Bankumsatz überein', $problems['bank']),
        ]));
    }

    /** @return list<string> */
    private function bankBlockers(AccountingPeriod $period): array
    {
        $accounts = $this->entityManager->getRepository(BankAccount::class)->findBy(['weg' => $period->getWeg()]);
        if ([] === $accounts) {
            return [];
        }
        $transactions = $this->entityManager->createQueryBuilder()
            ->select('bank')->from(BankTransaction::class, 'bank')
            ->where('bank.bankAccount IN (:accounts)')->andWhere('bank.bookingDate BETWEEN :start AND :end')
            ->setParameter('accounts', $accounts)
            ->setParameter('start', $period->getStartDate(), Types::DATE_IMMUTABLE)->setParameter('end', $period->getEndDate(), Types::DATE_IMMUTABLE)
            ->orderBy('bank.id', 'ASC')->getQuery()->getResult();
        if ([] === $transactions) {
            return [];
        }
        $allocated = [];
        $allocations = $this->entityManager->getRepository(AccountingEntryPaymentAllocation::class)
            ->findBy(['bankTransaction' => $transactions, 'status' => SettlementAllocationStatus::Confirmed]);
        foreach ($allocations as $allocation) {
            if ($allocation->getEntry()->getReviewStatus()->isAuthoritative()) {
                $id = (int) $allocation->getBankTransaction()->getId();
                $allocated[$id] = ($allocated[$id] ?? 0) + $allocation->getBankAmount()->minorUnits();
            }
        }
        $open = [];
        foreach ($transactions as $transaction) {
            $id = (int) $transaction->getId();
            if (($allocated[$id] ?? 0) !== $transaction->getAmount()->minorUnits()) {
                $open[] = $id;
            }
        }

        $blocker = $this->describe('Bankumsätze nicht vollständig zugeordnet', $open);

        return null === $blocker ? [] : [$blocker];
    }

    /** @param array<string, mixed> $row */
    private function source(array $row): string
    {
        return ('invoice' === $row['source_type'] ? 'Rechnung ' : 'Zahlung ') . $row['source_id'];
    }

    /** @param array<int|string> $items */
    private function describe(string $problem, array $items): ?string
    {
        $items = array_values(array_unique($items));
        if ([] === $items) {
            return null;
        }
        $shown = implode(', ', \array_slice($items, 0, 5));

        return \sprintf('%s: %d (%s%s%s)', $problem, \count($items), \is_int($items[0]) ? 'Nr. ' : '', $shown, \count($items) > 5 ? ' und weitere' : '');
    }
}
