<?php

declare(strict_types=1);

namespace App\Repository;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\LegacyWegAssignment;
use App\Entity\Weg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<LegacyWegAssignment> */
class LegacyWegAssignmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LegacyWegAssignment::class);
    }

    public function forSource(LegacyWegSource $type, int $sourceId): ?LegacyWegAssignment
    {
        return $this->findOneBy(['sourceType' => $type, 'sourceId' => $sourceId]);
    }

    /**
     * @param list<Weg> $wegs
     *
     * @return list<int>
     */
    public function sourceIdsForWegs(LegacyWegSource $type, array $wegs): array
    {
        if ([] === $wegs) {
            return [];
        }
        $rows = $this->createQueryBuilder('a')
            ->select('a.sourceId')
            ->where('a.sourceType = :type')
            ->andWhere('a.weg IN (:wegs)')
            ->setParameter('type', $type)
            ->setParameter('wegs', $wegs)
            ->getQuery()->getScalarResult();

        return array_map(static fn (array $row): int => (int) $row['sourceId'], $rows);
    }
}
