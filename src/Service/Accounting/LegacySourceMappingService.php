<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\LegacySourceIdentityConflict;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\User;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Security\LegacyWegAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class LegacySourceMappingService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private LegacyWegAccess $legacyAccess,
        private LegacySourceMappingRepository $mappings,
    ) {
    }

    public function map(LegacyWegSource $sourceType, int $sourceId, string $sourceVersion, AccountingEntry $entry, LegacyAccountingTargetRole $targetRole, string $targetKey): LegacySourceMapping
    {
        $weg = $this->legacyAccess->assertAllowed($sourceType, $sourceId, AccountingPermission::Write);
        if ($entry->getWeg() !== $weg && (null === $weg->getId() || $entry->getWeg()->getId() !== $weg->getId())) {
            throw new \DomainException('Legacy source and accounting entry must have the same explicit WEG assignment.');
        }
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted user is required to map a legacy source.');
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($entry->getWeg(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($entry->getPeriod(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entry->getPeriod());
            $this->entityManager->lock($entry, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entry);
            if (AccountingPeriodStatus::Closed === $entry->getPeriod()->getStatus()) {
                throw new \DomainException('Legacy mappings cannot be changed in a closed accounting period.');
            }
            $existing = $this->mappings->forIdentity($sourceType, $sourceId, $sourceVersion, $weg, $targetRole, mb_trim($targetKey));
            if (null !== $existing) {
                if (!$existing->hasTarget($entry)) {
                    throw new LegacySourceIdentityConflict('Legacy source identity already maps to another accounting entry.');
                }
                $connection->commit();

                return $existing;
            }
            $mapping = new LegacySourceMapping($sourceType, $sourceId, $sourceVersion, $weg, $entry, $targetRole, $targetKey, $actor, new \DateTimeImmutable());
            $this->entityManager->persist($mapping);
            $this->entityManager->flush();
            $connection->commit();

            return $mapping;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
