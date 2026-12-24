<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\BankAccount;
use App\Entity\Weg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BankAccount> */
class BankAccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BankAccount::class);
    }

    public function forIdentity(Weg $weg, string $identityHash): ?BankAccount
    {
        return $this->findOneBy(['weg' => $weg, 'accountIdentityHash' => $identityHash]);
    }
}
