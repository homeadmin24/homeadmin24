<?php

declare(strict_types=1);

namespace App\Tests\Accounting;

use App\Accounting\Comparison\LegacyCanonicalBankMovementComparator;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\SettlementAllocationStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\BankkontoTyp;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\Zahlung;
use PHPUnit\Framework\TestCase;

final class LegacyCanonicalBankMovementComparatorTest extends TestCase
{
    public function testSignedPartialAndCombinedPaymentsExposeOnlyUnreviewedOrDifferentMovements(): void
    {
        $weg = $this->id((new Weg())->setBezeichnung('Synthetic WEG')->setAdresse('A'), 1);
        $otherWeg = $this->id((new Weg())->setBezeichnung('Other WEG')->setAdresse('B'), 2);
        $period = $this->id(new AccountingPeriod($weg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31')), 11);
        $otherPeriod = $this->id(new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31')), 12);
        $author = (new User())->setEmail('synthetic@example.invalid')->setPassword('synthetic-hash');

        $transactions = [
            $this->transaction(1, 1, $weg, -10000, $author),
            $this->transaction(2, 2, $weg, 2500, $author),
            $this->transaction(5, 5, $otherWeg, -10000, $author),
            $this->transaction(6, 99, $weg, -10000, $author),
            $this->transaction(7, 7, $weg, -9000, $author),
            $this->transaction(8, 8, $weg, -10000, $author, '2024-12-31'),
            $this->transaction(9, 9, $weg, -10000, $author),
            $this->transaction(10, 10, $weg, -10000, $author),
            $this->transaction(11, 11, $weg, -10000, $author),
            $this->transaction(12, 12, $weg, -10000, $author),
            $this->transaction(13, 13, $weg, -10000, $author),
        ];
        $byId = [];
        foreach ($transactions as $transaction) {
            $byId[$transaction->getId()] = $transaction;
        }
        $old = $this->allocation($byId[1], $period, -10000, $author);
        $old->supersede($author, new \DateTimeImmutable());
        $allocations = [
            $old,
            $this->allocation($byId[1], $period, -6000, $author),
            $this->allocation($byId[1], $period, -4000, $author),
            $this->allocation($byId[2], $period, 2500, $author),
            $this->allocation($byId[10], $period, -6000, $author),
            $this->allocation($byId[11], $otherPeriod, -10000, $author),
            $this->allocation($byId[12], $period, -10000, $author, false),
            $this->allocation($byId[13], $period, -11000, $author),
        ];
        $proposed = $this->allocation($byId[1], $period, -10000, $author, true, false);
        $allocations[] = $proposed;
        $rows = [];
        for ($sourceId = 1; $sourceId <= 13; ++$sourceId) {
            $rows[] = [
                'decision' => 'accepted',
                'source_type' => 'payment',
                'source_id' => $sourceId,
                'settlement_candidate_id' => 3 === $sourceId ? null : $sourceId,
                'amount_minor_units' => 2 === $sourceId ? 2500 : -10000,
                'booking_date' => '2025-06-01',
            ];
        }
        $rows[] = ['decision' => 'rejected', 'source_type' => 'payment', 'source_id' => 14];
        $rows[] = ['decision' => 'accepted', 'source_type' => 'invoice', 'source_id' => 15];

        self::assertSame([
            'checked' => 13,
            'matched' => 2,
            'differences' => [
                ['source_type' => 'payment', 'source_id' => 3, 'code' => 'bank_transaction_unlinked'],
                ['source_type' => 'payment', 'source_id' => 4, 'code' => 'bank_transaction_missing'],
                ['source_type' => 'payment', 'source_id' => 5, 'code' => 'tenant_mismatch'],
                ['source_type' => 'payment', 'source_id' => 6, 'code' => 'payment_link_mismatch'],
                ['source_type' => 'payment', 'source_id' => 7, 'code' => 'bank_amount_mismatch'],
                ['source_type' => 'payment', 'source_id' => 8, 'code' => 'bank_date_mismatch'],
                ['source_type' => 'payment', 'source_id' => 9, 'code' => 'allocation_unconfirmed'],
                ['source_type' => 'payment', 'source_id' => 10, 'code' => 'allocation_incomplete'],
                ['source_type' => 'payment', 'source_id' => 11, 'code' => 'allocation_period_mismatch'],
                ['source_type' => 'payment', 'source_id' => 12, 'code' => 'entry_not_confirmed'],
                ['source_type' => 'payment', 'source_id' => 13, 'code' => 'allocation_overallocated'],
            ],
        ], (new LegacyCanonicalBankMovementComparator())->compare($period, ['weg_id' => 1, 'period_id' => 11, 'rows' => $rows], $transactions, $allocations));
    }

    private function transaction(int $id, int $paymentId, Weg $weg, int $minorUnits, User $author, string $date = '2025-06-01'): BankTransaction
    {
        $account = new BankAccount($weg, BankkontoTyp::HAUSGELD, BankAccount::fingerprint('synthetic-' . $weg->getId()), null, new \DateTimeImmutable(), $author);
        $payment = $this->id((new Zahlung())->setDatum(new \DateTime($date))->setBetrag('1.00'), $paymentId);
        $transaction = new BankTransaction($account, BankTransactionSource::Csv, str_repeat('a', 64), 'row-' . $id, Money::fromMinorUnits($minorUnits), new \DateTimeImmutable($date), null, null, null, null, null, $payment, new \DateTimeImmutable(), $author);

        return $this->id($transaction, $id);
    }

    private function allocation(BankTransaction $transaction, AccountingPeriod $period, int $minorUnits, User $author, bool $confirmedEntry = true, bool $confirmedAllocation = true): AccountingEntryPaymentAllocation
    {
        $entry = new AccountingEntry($transaction->getWeg(), $period, Money::fromMinorUnits(abs($minorUnits)), AccountingCategory::OperatingCost, AccountingEntryType::Expense, new \DateTimeImmutable('2025-06-01'), null, null, null, 'synthetic', null, new \DateTimeImmutable());
        if ($confirmedEntry) {
            $entry->review(ReviewStatus::Confirmed, new \DateTimeImmutable());
        }
        $allocation = new AccountingEntryPaymentAllocation($entry, $transaction, Money::fromMinorUnits($minorUnits), $author, new \DateTimeImmutable());
        if ($confirmedAllocation) {
            $allocation->review(SettlementAllocationStatus::Confirmed, $author, new \DateTimeImmutable());
        }

        return $allocation;
    }

    /** @template T of object
     * @param T $entity
     *
     * @return T
     */
    private function id(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);

        return $entity;
    }
}
