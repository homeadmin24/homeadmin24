<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AiQueryResponse;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AiQueryResponse>
 */
class AiQueryResponseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiQueryResponse::class);
    }

    /**
     * Get good Claude answers for training Ollama.
     *
     * @return AiQueryResponse[]
     */
    public function getGoodClaudeExamplesForWeg(int $wegId, int $limit = 10): array
    {
        return $this->createQueryBuilder('r')
            ->innerJoin('r.tenantAssignment', 'tenant')
            ->where('tenant.weg = :wegId')
            ->andWhere('r.provider = :provider')
            ->andWhere('r.userRating = :rating')
            ->andWhere('r.wasUsedForTraining = false')
            ->setParameter('provider', 'claude')
            ->setParameter('wegId', $wegId)
            ->setParameter('rating', 'good')
            ->orderBy('r.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findForWeg(int $responseId, \App\Entity\Weg $weg): ?AiQueryResponse
    {
        return $this->createQueryBuilder('r')
            ->innerJoin('r.tenantAssignment', 'tenant')
            ->andWhere('r.id = :responseId')
            ->andWhere('tenant.weg = :weg')
            ->setParameter('responseId', $responseId)
            ->setParameter('weg', $weg)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Get metrics for comparison.
     *
     * @return list<array<string, mixed>>
     */
    public function getProviderMetrics(): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $sql = '
            SELECT
                provider,
                COUNT(*) as query_count,
                AVG(response_time) as avg_response_time,
                SUM(cost) as total_cost,
                SUM(CASE WHEN user_rating = "good" THEN 1 ELSE 0 END) as good_ratings,
                SUM(CASE WHEN user_rating = "bad" THEN 1 ELSE 0 END) as bad_ratings
            FROM ai_query_response
            GROUP BY provider
        ';

        return $conn->executeQuery($sql)->fetchAllAssociative();
    }

    /**
     * Mark examples as used for training.
     *
     * @param list<int|null> $ids
     */
    public function markAsUsedForTraining(array $ids): void
    {
        $this->createQueryBuilder('r')
            ->update()
            ->set('r.wasUsedForTraining', 'true')
            ->where('r.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }
}
