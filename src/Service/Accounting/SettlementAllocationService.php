<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\SettlementAllocationConflict;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Accounting\Value\SettlementAllocationStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\BankTransaction;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\Accounting\AccountingEntryPaymentAllocationRepository;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class SettlementAllocationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private AccountingEntryPaymentAllocationRepository $allocations,
    ) {
    }

    public function propose(
        AccountingEntry $entry,
        BankTransaction $transaction,
        Money $bankAmount,
        ?AccountingEntryPaymentAllocation $supersedes = null,
    ): AccountingEntryPaymentAllocation {
        $actor = $this->actor();
        $weg = $this->validatePair($entry, $transaction);
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        $this->assertPeriodOpen($entry);
        if (null === $entry->getId() || null === $transaction->getId()) {
            throw new \InvalidArgumentException('Persisted entry and bank transaction are required.');
        }
        if (ReviewStatus::Confirmed !== $entry->getReviewStatus()) {
            throw new \DomainException('Settlement allocations require a confirmed accounting entry.');
        }
        if ('EUR' !== $transaction->getCurrency() || 'EUR' !== $entry->getCurrency()) {
            throw new \DomainException('Settlement allocation requires matching EUR currencies.');
        }
        $this->assertWithinTransaction($transaction, $bankAmount);
        if (null !== $supersedes && SettlementAllocationStatus::Confirmed !== $supersedes->getStatus()) {
            throw new \DomainException('Only a confirmed allocation can be superseded.');
        }

        $allocation = new AccountingEntryPaymentAllocation($entry, $transaction, $bankAmount, $actor, new \DateTimeImmutable(), $supersedes);
        $this->entityManager->persist($allocation);
        $this->entityManager->flush();

        return $allocation;
    }

    public function confirm(AccountingEntryPaymentAllocation $allocation): AccountingEntryPaymentAllocation
    {
        return $this->review($allocation, SettlementAllocationStatus::Confirmed);
    }

    public function reject(AccountingEntryPaymentAllocation $allocation): AccountingEntryPaymentAllocation
    {
        return $this->review($allocation, SettlementAllocationStatus::Rejected);
    }

    private function review(AccountingEntryPaymentAllocation $allocation, SettlementAllocationStatus $status): AccountingEntryPaymentAllocation
    {
        $actor = $this->actor();
        $entry = $allocation->getEntry();
        $transaction = $allocation->getBankTransaction();
        $weg = $this->validatePair($entry, $transaction);
        if (null === $allocation->getId()) {
            throw new \InvalidArgumentException('A persisted settlement proposal is required.');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($weg, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($entry->getPeriod(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entry->getPeriod());
            $this->entityManager->lock($transaction->getBankAccount(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($transaction, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($entry, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($allocation, LockMode::PESSIMISTIC_WRITE);
            if (SettlementAllocationStatus::Proposed !== $allocation->getStatus()) {
                if ($allocation->getStatus() === $status) {
                    $connection->commit();

                    return $allocation;
                }
                throw new SettlementAllocationConflict('The settlement allocation has already been reviewed.');
            }
            $this->assertPeriodOpen($entry);
            if (SettlementAllocationStatus::Confirmed === $status) {
                if (ReviewStatus::Confirmed !== $entry->getReviewStatus()) {
                    throw new \DomainException('Settlement allocations require a confirmed accounting entry.');
                }
                $this->assertWithinTransaction($transaction, $allocation->getBankAmount());
                $alreadyAllocated = $this->allocations->confirmedBankAmountMinorUnits($transaction);
                $superseded = $allocation->getSupersedes();
                if (null !== $superseded) {
                    $this->entityManager->lock($superseded, LockMode::PESSIMISTIC_WRITE);
                    if (SettlementAllocationStatus::Confirmed !== $superseded->getStatus()) {
                        throw new SettlementAllocationConflict('The allocation selected for replacement is no longer confirmed.');
                    }
                    $alreadyAllocated -= $superseded->getBankAmount()->minorUnits();
                }
                $newTotal = $alreadyAllocated + $allocation->getBankAmount()->minorUnits();
                if (($newTotal < 0) !== ($transaction->getAmount()->minorUnits() < 0)
                    || abs($newTotal) > abs($transaction->getAmount()->minorUnits())) {
                    throw new SettlementAllocationConflict('Confirmed allocations cannot exceed the signed bank transaction amount.');
                }
                if (null !== $superseded) {
                    $superseded->supersede($actor, new \DateTimeImmutable());
                }
            }
            $allocation->review($status, $actor, new \DateTimeImmutable());
            $this->entityManager->flush();
            $connection->commit();

            return $allocation;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function validatePair(AccountingEntry $entry, BankTransaction $transaction): Weg
    {
        $entryWeg = $entry->getWeg();
        $transactionWeg = $transaction->getWeg();
        if (!$this->sameWeg($entryWeg, $transactionWeg)) {
            throw new \DomainException('Settlement entry and bank transaction must belong to the same WEG.');
        }

        return $entryWeg;
    }

    private function assertPeriodOpen(AccountingEntry $entry): void
    {
        if (AccountingPeriodStatus::Closed === $entry->getPeriod()->getStatus()) {
            throw new \DomainException('Settlement allocations cannot be changed in a closed accounting period.');
        }
    }

    private function assertWithinTransaction(BankTransaction $transaction, Money $bankAmount): void
    {
        $transactionAmount = $transaction->getAmount()->minorUnits();
        $allocationAmount = $bankAmount->minorUnits();
        if (0 === $transactionAmount || 0 === $allocationAmount
            || ($transactionAmount < 0) !== ($allocationAmount < 0)
            || abs($allocationAmount) > abs($transactionAmount)) {
            throw new \DomainException('Allocation must preserve the bank sign and not exceed the transaction amount.');
        }
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function actor(): User
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted user is required to review settlement allocations.');
        }

        return $actor;
    }
}
