<?php

declare(strict_types=1);

namespace App\Accounting\Backfill;

use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;

/** Builds a deterministic, read-only plan without deriving missing WEG links. */
final class LegacyBackfillPreviewPlanner
{
    /**
     * @param list<array{
     *     source_type: 'invoice'|'payment'|'document',
     *     source_id: int,
     *     source_hash: string,
     *     amount: string|null,
     *     booking_date: string|null,
     *     explicit_weg_id: int|null,
     *     related_weg_id: int|null,
     *     assigned_year: int|null,
     *     simulation: bool,
     *     file_available: bool,
     *     bank_transaction_id: int|null,
     *     bank_transaction_ambiguous: bool
     * }> $sources
     *
     * @return array<string, mixed>
     */
    public function build(Weg $weg, AccountingPeriod $period, string $mappingVersion, array $sources): array
    {
        $wegId = $weg->getId();
        if (null === $wegId || null === $period->getId() || !$this->sameWeg($weg, $period->getWeg())) {
            throw new \InvalidArgumentException('Persisted WEG and matching accounting period are required.');
        }
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $mappingVersion)) {
            throw new \InvalidArgumentException('Mapping version must be a SHA-256 hash.');
        }

        $rows = [];
        $totals = ['invoice' => 0, 'payment' => 0];
        $summary = ['accepted' => 0, 'rejected' => 0, 'excluded' => 0, 'accepted_amount_minor_units' => 0];
        $sourceCounts = ['invoice' => ['accepted' => 0, 'rejected' => 0, 'excluded' => 0], 'payment' => ['accepted' => 0, 'rejected' => 0, 'excluded' => 0], 'document' => ['accepted' => 0, 'rejected' => 0, 'excluded' => 0]];
        foreach ($sources as $source) {
            $amount = null;
            $reason = null;
            $decision = 'accepted';
            if ($source['simulation']) {
                $decision = 'excluded';
                $reason = 'simulation_excluded';
            } elseif ($source['source_id'] <= 0) {
                $decision = 'rejected';
                $reason = 'invalid_source_id';
            } elseif (1 !== preg_match('/^[a-f0-9]{64}$/D', $source['source_hash'])) {
                $decision = 'rejected';
                $reason = 'missing_source_hash';
            } elseif (null === $source['explicit_weg_id']) {
                $decision = 'rejected';
                $reason = 'explicit_weg_assignment_required';
            } elseif ($source['explicit_weg_id'] !== $wegId) {
                $decision = 'rejected';
                $reason = 'source_weg_mismatch';
            } elseif ('payment' === $source['source_type'] && $source['bank_transaction_ambiguous']) {
                $decision = 'rejected';
                $reason = 'ambiguous_bank_transaction_link';
            } elseif (null !== $source['related_weg_id'] && $source['related_weg_id'] !== $wegId) {
                $decision = 'rejected';
                $reason = 'related_weg_mismatch';
            } elseif ('document' === $source['source_type'] && !$source['file_available']) {
                $decision = 'rejected';
                $reason = 'missing_file';
            } elseif ('document' !== $source['source_type'] && null === $source['amount']) {
                $decision = 'rejected';
                $reason = 'missing_amount';
            } elseif ('document' !== $source['source_type'] && null === $source['booking_date']) {
                $decision = 'rejected';
                $reason = 'missing_booking_date';
            } elseif ('document' !== $source['source_type'] && !$this->validDate($source['booking_date'])) {
                $decision = 'rejected';
                $reason = 'invalid_booking_date';
            } elseif ('document' !== $source['source_type'] && !$this->belongsToPeriod($source, $period)) {
                $decision = 'rejected';
                $reason = 'period_mismatch';
            }

            if ('accepted' === $decision && null !== $source['amount']) {
                try {
                    $amount = Money::fromCanonical($source['amount'])->minorUnits();
                } catch (\InvalidArgumentException|\OverflowException) {
                    $decision = 'rejected';
                    $reason = 'invalid_canonical_amount';
                }
            }
            if ('accepted' === $decision) {
                ++$summary['accepted'];
                ++$sourceCounts[$source['source_type']]['accepted'];
                if (null !== $amount) {
                    $totals[$source['source_type']] += $amount;
                    $summary['accepted_amount_minor_units'] += $amount;
                }
            } elseif ('rejected' === $decision) {
                ++$summary['rejected'];
                ++$sourceCounts[$source['source_type']]['rejected'];
            } else {
                ++$summary['excluded'];
                ++$sourceCounts[$source['source_type']]['excluded'];
            }

            $rows[] = [
                'source_type' => $source['source_type'],
                'source_id' => $source['source_id'],
                'source_sha256' => $source['source_hash'],
                'decision' => $decision,
                'reason' => $reason,
                'target_type' => match (true) {
                    'payment' === $source['source_type'] && null !== $source['bank_transaction_id'] => 'AccountingEntry+SettlementAllocation',
                    'payment' === $source['source_type'] => 'AccountingEntry+LegacySourceMapping',
                    'invoice' === $source['source_type'] => 'AccountingEntry+AccountingEntryInvoiceLink',
                    default => 'DocumentVersion+EvidenceReference',
                },
                'settlement_candidate_id' => $source['bank_transaction_id'],
                'target_key' => $source['source_type'] . ':' . $source['source_id'] . ':' . mb_substr($source['source_hash'], 0, 32),
                'amount_minor_units' => $amount,
                'booking_date' => $source['booking_date'],
                'assigned_year' => $source['assigned_year'],
            ];
        }

        usort($rows, static fn (array $left, array $right): int => [$left['source_type'], $left['source_id']] <=> [$right['source_type'], $right['source_id']]);
        $plan = [
            'format_version' => 1,
            'mode' => 'dry_run',
            'weg_id' => $wegId,
            'period_id' => $period->getId(),
            'period_start' => $period->getStartDate()->format('Y-m-d'),
            'period_end' => $period->getEndDate()->format('Y-m-d'),
            'mapping_version' => $mappingVersion,
            'legacy_settlement_status_used' => false,
            'summary' => $summary + ['source_counts' => $sourceCounts, 'invoice_amount_minor_units' => $totals['invoice'], 'payment_amount_minor_units' => $totals['payment']],
            'rows' => $rows,
        ];
        $plan['plan_sha256'] = hash('sha256', json_encode($plan, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));

        return $plan;
    }

    /** @param array{source_type: 'invoice'|'payment'|'document', booking_date: string|null, assigned_year: int|null} $source */
    private function belongsToPeriod(array $source, AccountingPeriod $period): bool
    {
        $date = new \DateTimeImmutable($source['booking_date'] ?? '1970-01-01');
        if ('payment' === $source['source_type'] && null !== $source['assigned_year']) {
            return (int) $period->getStartDate()->format('Y') === $source['assigned_year'];
        }

        return $date >= $period->getStartDate() && $date <= $period->getEndDate();
    }

    private function validDate(?string $date): bool
    {
        if (null === $date) {
            return false;
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = \DateTimeImmutable::getLastErrors();

        return false !== $parsed && $parsed->format('Y-m-d') === $date && (false === $errors || (0 === $errors['warning_count'] && 0 === $errors['error_count']));
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
