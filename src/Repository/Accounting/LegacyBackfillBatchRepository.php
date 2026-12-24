<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Weg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<LegacyBackfillBatch> */
class LegacyBackfillBatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LegacyBackfillBatch::class);
    }

    public function forPlan(Weg $weg, AccountingPeriod $period, string $planSha256): ?LegacyBackfillBatch
    {
        return $this->findOneBy(['weg' => $weg, 'period' => $period, 'planSha256' => $planSha256]);
    }
}
