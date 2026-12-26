<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Exception\PeriodTakeoverConflict;
use App\Accounting\Value\AccountingPeriodReadiness;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\EntryKind;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\LegacyWegAssignment;
use App\Entity\WegKontostand;
use App\Entity\Zahlung;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Freezes the entries and master data of one WEG as an input version for the preview.
 *
 * Every payment that the statements of the year count or list must be a current entry. Otherwise the
 * preview would silently show wrong amounts. Entries may still be unconfirmed, because it is a draft.
 *
 * @phpstan-type PaymentRow array{payment: Zahlung, hash: string, entry: AccountingEntry|null, kind: EntryKind|null, problem: string|null}
 * @phpstan-type Gap array{year: int, period: AccountingPeriod|null, problems: array<string, list<int>>}
 */
final readonly class HgaInputVersionBuilder
{
    public const string MISSING = 'Noch nicht als Buchung übernommen';
    public const string CHANGED = 'Nach der Übernahme geändert';
    public const string REJECTED = 'Buchung zurückgewiesen';

    /** The settings the statements read; other settings stay out of the version. */
    private const array SETTINGS = ['hga.section_headers', 'hga.standard_texts', 'hga.weg.%d.section_headers', 'hga.weg.%d.standard_texts'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private WegMembershipAccess $access,
        private PeriodTakeoverReader $reader,
        private AccountingPeriodReadiness $readiness,
        private AccountingHgaInputSnapshotService $snapshots,
        private CanonicalHgaReportService $reports,
    ) {
    }

    /** @return list<Gap> payments the preview needs that are no current entry, by the year they belong to */
    public function gaps(AccountingPeriod $period): array
    {
        $this->access->assertAllowed($period->getWeg(), AccountingPermission::Read);

        return $this->gapsOf($period, $this->payments($period));
    }

    /** Returns the existing version when nothing has changed since. */
    public function create(AccountingPeriod $period): AccountingHgaInputSnapshot
    {
        $this->access->assertAllowed($period->getWeg(), AccountingPermission::Write);
        $year = self::year($period);

        return $this->entityManager->getConnection()->transactional(function () use ($period, $year): AccountingHgaInputSnapshot {
            $rows = $this->payments($period);
            if ([] !== $this->gapsOf($period, $rows)) {
                throw new PeriodTakeoverConflict('Es fehlen noch Buchungen. Sie stehen unter „Was noch fehlt“.');
            }
            $wegId = (int) $period->getWeg()->getId();
            $payments = [];
            foreach ($rows as $row) {
                $entry = $row['entry'];
                if (null !== $row['problem'] || null === $entry) {
                    continue;
                }
                $payments[(int) $row['payment']->getId()] = [
                    'entry_id' => (int) $entry->getId(),
                    'entry_revision' => $entry->getRevision(),
                    'review_status' => $entry->getReviewStatus()->value,
                    'source_sha256' => $row['hash'],
                    'amount_minor_units' => $entry->getAmount()->minorUnits(),
                    'amount_basis' => EntryKind::Cost === $row['kind'] ? 'cost_from_bank_movement' : 'bank_movement',
                ];
            }
            foreach ($this->rows('SELECT * FROM zahlung WHERE id IN (?) ORDER BY id', array_keys($payments)) as $metadata) {
                unset($metadata['betrag']);
                $payments[(int) $metadata['id']]['metadata'] = $metadata;
            }
            $snapshot = $this->snapshots->capture($period, [
                'weg_id' => $wegId,
                'year' => $year,
                'tables' => $this->tables($wegId, array_column($payments, 'metadata')),
                'accounting_payments' => array_values($payments),
                'blockers' => AccountingPeriodStatus::Closed === $period->getStatus() ? [] : $this->readiness->blockers($period),
            ], ['source' => 'accounting_period_page']);
            // A version that cannot be calculated is not kept.
            foreach (['eigentuemer', 'mieter'] as $type) {
                $this->reports->generate($snapshot, $type);
            }

            return $snapshot;
        });
    }

    /**
     * @param list<PaymentRow> $rows
     *
     * @return list<Gap>
     */
    private function gapsOf(AccountingPeriod $period, array $rows): array
    {
        $year = self::year($period);
        [$start, $end] = $this->range($period, $year);
        $problems = [];
        foreach ($rows as $row) {
            $payment = $row['payment'];
            $date = $payment->getDatum()?->format('Y-m-d') ?? '';
            if (null === $row['problem'] || ($payment->getAbrechnungsjahrZuordnung() !== $year && ($date < $start || $date > $end))) {
                continue;
            }
            $problems[$payment->getAbrechnungsjahrZuordnung() ?? (int) mb_substr($date, 0, 4)][$row['problem']][] = (int) $payment->getId();
        }
        ksort($problems);
        $periods = [];
        foreach ([] === $problems ? [] : $this->entityManager->getRepository(AccountingPeriod::class)->findBy(['weg' => $period->getWeg()]) as $other) {
            $periods[(int) $other->getStartDate()->format('Y')] ??= $other;
        }

        return array_map(static fn (int $gapYear): array => ['year' => $gapYear, 'period' => $periods[$gapYear] ?? null, 'problems' => $problems[$gapYear]], array_keys($problems));
    }

    /**
     * The days whose payments a statement lists: the year, and the days up to the recorded balances.
     *
     * @return array{string, string}
     */
    private function range(AccountingPeriod $period, int $year): array
    {
        $start = $year . '-01-01';
        $end = $year . '-12-31';
        foreach ($this->entityManager->getRepository(WegKontostand::class)->findBy(['weg' => $period->getWeg(), 'year' => $year]) as $balance) {
            $start = min($start, $balance->getStichtagStart()?->format('Y-m-d') ?? $start);
            $end = max($end, $balance->getStichtagEnd()?->format('Y-m-d') ?? $end);
        }

        return [$start, $end];
    }

    /** @return list<PaymentRow> all real payments assigned to the WEG with their current entry */
    private function payments(AccountingPeriod $period): array
    {
        $weg = $period->getWeg();
        $payments = $this->entityManager->createQueryBuilder()
            ->select('payment', 'unit', 'invoice')->from(Zahlung::class, 'payment')->leftJoin('payment.eigentuemer', 'unit')->leftJoin('payment.rechnung', 'invoice')
            ->where('payment.id IN (SELECT assignment.sourceId FROM ' . LegacyWegAssignment::class . ' assignment WHERE assignment.sourceType = :type AND assignment.weg = :weg)')
            ->andWhere('payment.isSimulation = false')
            ->setParameter('type', LegacyWegSource::Zahlung)->setParameter('weg', $weg)
            ->orderBy('payment.id', 'ASC')->getQuery()->getResult();
        $invoiceWegs = $transactions = $entries = [];
        foreach ($this->entityManager->getRepository(LegacyWegAssignment::class)->findBy(['sourceType' => LegacyWegSource::Rechnung]) as $assignment) {
            $invoiceWegs[$assignment->getSourceId()] = $assignment->getWeg()->getId();
        }
        foreach ([] === $payments ? [] : $this->entityManager->getRepository(BankTransaction::class)->findBy(['legacyPayment' => $payments]) as $transaction) {
            $transactions[(int) $transaction->getLegacyPayment()?->getId()][] = (int) $transaction->getId();
        }
        foreach ($this->entityManager->getRepository(LegacySourceMapping::class)->findBy(['weg' => $weg, 'sourceType' => LegacyWegSource::Zahlung], ['id' => 'ASC']) as $mapping) {
            $entries[$mapping->getSourceId()][$mapping->getSourceVersion()] = $mapping->getEntry();
        }
        $rows = [];
        foreach ($payments as $payment) {
            $id = (int) $payment->getId();
            $hash = LegacyBackfillSourceFingerprint::payment($payment, $payment->getEigentuemer()?->getWeg()?->getId(), $invoiceWegs[$payment->getRechnung()?->getId() ?? 0] ?? null, $transactions[$id] ?? []);
            $entry = $entries[$id][$hash] ?? null;
            $kind = null === $entry ? null : $this->reader->kind($entry);
            $rows[] = ['payment' => $payment, 'hash' => $hash, 'entry' => $entry, 'kind' => $kind, 'problem' => match (true) {
                !isset($entries[$id]) => self::MISSING,
                null === $entry => self::CHANGED,
                null === $kind || !\in_array($entry->getReviewStatus(), [ReviewStatus::Proposed, ReviewStatus::Confirmed], true) => self::REJECTED,
                default => null,
            }];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $payments
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function tables(int $wegId, array $payments): array
    {
        $tables = [];
        foreach (['kostenkonto', 'zahlungskategorie', 'umlageschluessel'] as $table) {
            $tables[$table] = $this->rows('SELECT * FROM ' . $table . ' ORDER BY id');
        }
        $tables['weg'] = $this->rows('SELECT * FROM weg WHERE id IN (?)', [$wegId]);
        foreach (['weg_einheit', 'weg_kontostand', 'weg_wirtschaftsplan_config', 'heiz_wasserkosten', 'legacy_weg_assignment'] as $table) {
            $tables[$table] = $this->rows('SELECT * FROM ' . $table . ' WHERE weg_id IN (?) ORDER BY id', [$wegId]);
        }
        foreach (['weg_einheit_vorauszahlung', 'umlageschluessel_einheit'] as $table) {
            $tables[$table] = $this->rows('SELECT * FROM ' . $table . ' WHERE weg_einheit_id IN (?) ORDER BY id', array_column($tables['weg_einheit'], 'id'));
        }
        $invoices = array_filter($tables['legacy_weg_assignment'], static fn (array $row): bool => LegacyWegSource::Rechnung->value === $row['source_type']);
        $tables['rechnung'] = $this->rows('SELECT * FROM rechnung WHERE id IN (?) ORDER BY id', array_column($invoices, 'source_id'));
        $suppliers = array_values(array_unique(array_filter([...array_column($tables['rechnung'], 'dienstleister_id'), ...array_column($payments, 'dienstleister_id')])));
        $tables['dienstleister'] = $this->rows('SELECT * FROM dienstleister WHERE id IN (?) ORDER BY id', $suppliers);
        foreach ($tables['dienstleister'] as $index => $supplier) {
            // Settings for reading invoices have no place in a statement.
            unset($supplier['parser_config'], $supplier['ai_parsing_prompt']);
            $tables['dienstleister'][$index] = $supplier;
        }
        $tables['system_config'] = $this->rows('SELECT * FROM system_config WHERE config_key IN (?) ORDER BY id', array_map(static fn (string $key): string => \sprintf($key, $wegId), self::SETTINGS));

        return $tables;
    }

    /**
     * @param list<mixed>|null $values for the single IN (?) of the query
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, ?array $values = null): array
    {
        if (null === $values) {
            return $this->entityManager->getConnection()->fetchAllAssociative($sql);
        }

        return [] === $values ? [] : $this->entityManager->getConnection()->fetchAllAssociative($sql, [$values], [ArrayParameterType::STRING]);
    }

    private static function year(AccountingPeriod $period): int
    {
        $year = $period->getStartDate()->format('Y');
        if ($period->getStartDate()->format('Y-m-d') !== $year . '-01-01' || $period->getEndDate()->format('Y-m-d') !== $year . '-12-31') {
            throw new PeriodTakeoverConflict('Eine Vorschau gibt es nur für ein ganzes Kalenderjahr.');
        }

        return (int) $year;
    }
}
