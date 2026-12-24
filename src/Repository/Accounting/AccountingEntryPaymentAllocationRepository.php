<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\BankTransaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccountingEntryPaymentAllocation> */
class AccountingEntryPaymentAllocationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountingEntryPaymentAllocation::class);
    }

    public function confirmedBankAmountMinorUnits(BankTransaction $transaction): int
    {
        $sum = $this->createQueryBuilder('allocation')
            ->select('COALESCE(SUM(allocation.bankAmountMinorUnits), 0)')
            ->andWhere('allocation.bankTransaction = :transaction')
            ->andWhere('allocation.status = :confirmed')
            ->setParameter('transaction', $transaction)
            ->setParameter('confirmed', \App\Accounting\Value\SettlementAllocationStatus::Confirmed)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $sum;
    }
}
