<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<LegacyBackfillBatchItem> */
class LegacyBackfillBatchItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LegacyBackfillBatchItem::class);
    }

    public function forSource(LegacyBackfillBatch $batch, string $sourceType, int $sourceId): ?LegacyBackfillBatchItem
    {
        return $this->findOneBy(['batch' => $batch, 'sourceType' => $sourceType, 'sourceId' => $sourceId]);
    }

    /** @return list<LegacyBackfillBatchItem> */
    public function pending(LegacyBackfillBatch $batch, int $limit): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new \InvalidArgumentException('Backfill batch size must be between 1 and 500.');
        }

        return $this->createQueryBuilder('item')
            ->andWhere('item.batch = :batch')
            ->andWhere('item.status = :status')
            ->setParameter('batch', $batch)
            ->setParameter('status', \App\Accounting\Value\LegacyBackfillItemStatus::Pending)
            ->orderBy('item.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
