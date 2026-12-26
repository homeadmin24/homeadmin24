<?php

declare(strict_types=1);

namespace App\Accounting\Comparison;

use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacySourceMapping;

/** Read-only provenance comparison. It makes no claim about HGA result parity. */
final class LegacyCanonicalSourceComparator
{
    /**
     * @param array<string, mixed>      $preview  a LegacyBackfillPreviewPlanner result
     * @param list<LegacySourceMapping> $mappings persisted mappings for the selected WEG
     *
     * @return array{checked: int, matched: int, differences: list<array{source_type: string, source_id: int, code: string}>}
     */
    public function compare(AccountingPeriod $period, array $preview, array $mappings): array
    {
        $wegId = $period->getWeg()->getId();
        if (null === $wegId || null === $period->getId() || $preview['weg_id'] !== $wegId || $preview['period_id'] !== $period->getId()) {
            throw new \InvalidArgumentException('Preview, period and persisted WEG must match.');
        }

        $differences = [];
        $checked = 0;
        $matched = 0;
        foreach ($preview['rows'] as $row) {
            if ('accepted' !== $row['decision'] || !\in_array($row['source_type'], ['invoice', 'payment'], true)) {
                continue;
            }
            ++$checked;
            $sourceType = 'invoice' === $row['source_type'] ? 'rechnung' : 'zahlung';
            $candidates = array_values(array_filter($mappings, static fn (LegacySourceMapping $mapping): bool => $mapping->getSourceType()->value === $sourceType && $mapping->getSourceId() === $row['source_id']));
            $code = null;
            if ([] === $candidates) {
                $code = 'not_backfilled';
            } elseif ([] === array_filter($candidates, static fn (LegacySourceMapping $mapping): bool => $mapping->getSourceVersion() === $row['source_sha256'])) {
                $code = 'source_changed';
            } else {
                $current = array_filter($candidates, static fn (LegacySourceMapping $mapping): bool => $mapping->getSourceVersion() === $row['source_sha256']);
                foreach ($current as $mapping) {
                    if ($mapping->getWeg()->getId() !== $wegId || $mapping->getEntry()->getWeg()->getId() !== $wegId) {
                        $code = 'tenant_mismatch';
                        break;
                    }
                    if ($mapping->getEntry()->getPeriod()->getId() !== $period->getId()) {
                        $code = 'period_mismatch';
                        break;
                    }
                }
            }
            if (null === $code) {
                ++$matched;
            } else {
                $differences[] = ['source_type' => $row['source_type'], 'source_id' => $row['source_id'], 'code' => $code];
            }
        }

        return ['checked' => $checked, 'matched' => $matched, 'differences' => $differences];
    }
}
