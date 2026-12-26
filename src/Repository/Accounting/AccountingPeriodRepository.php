<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Accounting\Exception\OverlappingAccountingPeriod;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccountingPeriod> */
final class AccountingPeriodRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountingPeriod::class);
    }

    public function createNonOverlapping(
        Weg $weg,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
    ): AccountingPeriod {
        $startDate = $startDate->setTime(0, 0);
        $endDate = $endDate->setTime(0, 0);
        if ($endDate < $startDate) {
            throw new \InvalidArgumentException('Accounting period end must not precede its start.');
        }
        if (null === $weg->getId()) {
            throw new \InvalidArgumentException('Accounting periods require a persisted WEG.');
        }

        $connection = $this->getEntityManager()->getConnection();
        $connection->beginTransaction();

        try {
            $lockedWeg = $this->getEntityManager()->find(Weg::class, $weg->getId());
            if (!$lockedWeg instanceof Weg) {
                throw new \InvalidArgumentException('Accounting periods require an existing WEG.');
            }
            $this->getEntityManager()->lock($lockedWeg, LockMode::PESSIMISTIC_WRITE);
            $overlapQuery = $this->createQueryBuilder('period')
                ->andWhere('period.weg = :weg')
                ->andWhere('period.startDate <= :endDate')
                ->andWhere('period.endDate >= :startDate')
                ->setParameter('weg', $lockedWeg)
                ->setParameter('startDate', $startDate)
                ->setParameter('endDate', $endDate)
                ->setMaxResults(1)
                ->getQuery();
            // Force a current read: find() above may already have opened a
            // REPEATABLE READ snapshot before waiting for the WEG row lock.
            $overlapQuery->setLockMode(LockMode::PESSIMISTIC_WRITE);
            $overlap = $overlapQuery->getOneOrNullResult();

            if (null !== $overlap) {
                throw new OverlappingAccountingPeriod();
            }

            $period = new AccountingPeriod($lockedWeg, $startDate, $endDate);
            $this->getEntityManager()->persist($period);
            $this->getEntityManager()->flush();
            $connection->commit();

            return $period;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $exception;
        }
    }
}
