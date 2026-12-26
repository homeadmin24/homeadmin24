<?php

declare(strict_types=1);

namespace App\Accounting\Comparison;

use App\Accounting\Value\SettlementAllocationStatus;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankTransaction;

/** Read-only comparison of accepted legacy payments with explicit bank movements and reviewed allocations. */
final class LegacyCanonicalBankMovementComparator
{
    /**
     * @param array<string, mixed>                   $preview      a LegacyBackfillPreviewPlanner result
     * @param list<BankTransaction>                  $transactions persisted transactions referenced by the preview
     * @param list<AccountingEntryPaymentAllocation> $allocations  allocations for those transactions, including history
     *
     * @return array{checked: int, matched: int, differences: list<array{source_type: string, source_id: int, code: string}>}
     */
    public function compare(AccountingPeriod $period, array $preview, array $transactions, array $allocations): array
    {
        $wegId = $period->getWeg()->getId();
        $periodId = $period->getId();
        if (null === $wegId || null === $periodId || $preview['weg_id'] !== $wegId || $preview['period_id'] !== $periodId) {
            throw new \InvalidArgumentException('Preview, period and persisted WEG must match.');
        }

        $byId = [];
        foreach ($transactions as $transaction) {
            if (null !== $transaction->getId()) {
                $byId[$transaction->getId()] = $transaction;
            }
        }

        $result = ['checked' => 0, 'matched' => 0, 'differences' => []];
        foreach ($preview['rows'] as $row) {
            if ('accepted' !== $row['decision'] || 'payment' !== $row['source_type']) {
                continue;
            }
            ++$result['checked'];
            $transactionId = $row['settlement_candidate_id'];
            $transaction = null === $transactionId ? null : ($byId[$transactionId] ?? null);
            $code = null;
            if (null === $transactionId) {
                $code = 'bank_transaction_unlinked';
            } elseif (null === $transaction) {
                $code = 'bank_transaction_missing';
            } elseif ($transaction->getWeg()->getId() !== $wegId) {
                $code = 'tenant_mismatch';
            } elseif ($transaction->getLegacyPayment()?->getId() !== $row['source_id']) {
                $code = 'payment_link_mismatch';
            } elseif ($transaction->getAmount()->minorUnits() !== $row['amount_minor_units']) {
                $code = 'bank_amount_mismatch';
            } elseif ($transaction->getBookingDate()->format('Y-m-d') !== $row['booking_date']) {
                $code = 'bank_date_mismatch';
            } else {
                $confirmed = 0;
                $count = 0;
                foreach ($allocations as $allocation) {
                    if ($allocation->getBankTransaction()->getId() !== $transactionId || SettlementAllocationStatus::Confirmed !== $allocation->getStatus()) {
                        continue;
                    }
                    ++$count;
                    if ($allocation->getWeg()->getId() !== $wegId || $allocation->getEntry()->getWeg()->getId() !== $wegId) {
                        $code = 'allocation_tenant_mismatch';
                        break;
                    }
                    if ($allocation->getEntry()->getPeriod()->getId() !== $periodId) {
                        $code = 'allocation_period_mismatch';
                        break;
                    }
                    if (!$allocation->getEntry()->getReviewStatus()->isAuthoritative()) {
                        $code = 'entry_not_confirmed';
                        break;
                    }
                    $confirmed += $allocation->getBankAmount()->minorUnits();
                }
                if (null === $code) {
                    if (0 === $count) {
                        $code = 'allocation_unconfirmed';
                    } elseif ($confirmed !== $transaction->getAmount()->minorUnits()) {
                        $code = abs($confirmed) > abs($transaction->getAmount()->minorUnits()) ? 'allocation_overallocated' : 'allocation_incomplete';
                    }
                }
            }

            if (null === $code) {
                ++$result['matched'];
            } else {
                $result['differences'][] = ['source_type' => 'payment', 'source_id' => $row['source_id'], 'code' => $code];
            }
        }

        return $result;
    }
}
