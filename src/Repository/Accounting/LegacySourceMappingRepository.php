<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Weg;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<LegacySourceMapping> */
class LegacySourceMappingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LegacySourceMapping::class);
    }

    public function forIdentity(LegacyWegSource $sourceType, int $sourceId, string $sourceVersion, Weg $weg, LegacyAccountingTargetRole $targetRole, string $targetKey): ?LegacySourceMapping
    {
        return $this->findOneBy([
            'sourceType' => $sourceType,
            'sourceId' => $sourceId,
            'sourceVersion' => $sourceVersion,
            'weg' => $weg,
            'targetRole' => $targetRole,
            'targetKey' => $targetKey,
        ]);
    }
}
