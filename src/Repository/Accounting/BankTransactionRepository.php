<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Accounting\Value\BankTransactionSource;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankTransaction> */
class BankTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankTransaction::class);
    }

    public function forImportRow(BankAccount $account, BankTransactionSource $source, string $sourceSha256, string $rowKey): ?BankTransaction
    {
        return $this->findOneBy([
            'bankAccount' => $account,
            'sourceType' => $source,
            'sourceSha256' => $sourceSha256,
            'sourceRowKey' => $rowKey,
        ]);
    }
}
