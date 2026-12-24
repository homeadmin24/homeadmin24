<?php

declare(strict_types=1);

namespace App\Accounting\Comparison;

use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\Money;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingPeriod;

/** Compares reviewed invoice gross amounts with explicit canonical position amounts. */
final class LegacyCanonicalInvoiceAmountComparator
{
    /**
     * @param array<string, mixed>             $preview a LegacyBackfillPreviewPlanner result
     * @param list<AccountingEntryInvoiceLink> $links   persisted invoice position links
     *
     * @return array{checked: int, matched: int, differences: list<array{source_type: string, source_id: int, code: string}>}
     */
    public function compare(AccountingPeriod $period, array $preview, array $links): array
    {
        $wegId = $period->getWeg()->getId();
        if (null === $wegId || null === $period->getId() || $preview['weg_id'] !== $wegId || $preview['period_id'] !== $period->getId()) {
            throw new \InvalidArgumentException('Preview, period and persisted WEG must match.');
        }

        $result = ['checked' => 0, 'matched' => 0, 'differences' => []];
        foreach ($preview['rows'] as $row) {
            if ('accepted' !== $row['decision'] || 'invoice' !== $row['source_type']) {
                continue;
            }
            ++$result['checked'];
            $positionLinks = array_values(array_filter($links, static fn (AccountingEntryInvoiceLink $link): bool => $link->getInvoice()->getId() === $row['source_id'] && AccountingEntryInvoiceLinkRole::SupportingInvoice !== $link->getRole()));
            $code = null;
            if ([] === $positionLinks) {
                $code = 'invoice_positions_missing';
            } else {
                foreach ($positionLinks as $link) {
                    if ($link->getWeg()->getId() !== $wegId || $link->getEntry()->getWeg()->getId() !== $wegId) {
                        $code = 'tenant_mismatch';
                        break;
                    }
                    if ($link->getEntry()->getPeriod()->getId() !== $period->getId()) {
                        $code = 'period_mismatch';
                        break;
                    }
                    if (!$link->getEntry()->getReviewStatus()->isAuthoritative()) {
                        $code = 'entry_not_confirmed';
                        break;
                    }
                }
                if (null === $code) {
                    $sum = Money::fromMinorUnits(0);
                    foreach ($positionLinks as $link) {
                        $allocated = $link->getAllocatedAmountMinorUnits();
                        if (null === $allocated && 1 !== \count($positionLinks)) {
                            $code = 'invoice_allocation_unknown';
                            break;
                        }
                        $sum = $sum->plus(null === $allocated ? $link->getEntry()->getAmount() : Money::fromMinorUnits($allocated));
                    }
                    if (null === $code && $sum->minorUnits() !== $row['amount_minor_units']) {
                        $code = 'invoice_amount_mismatch';
                    }
                }
            }

            if (null === $code) {
                ++$result['matched'];
            } else {
                $result['differences'][] = ['source_type' => 'invoice', 'source_id' => $row['source_id'], 'code' => $code];
            }
        }

        return $result;
    }
}
