<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillOperationApplier;
use App\Accounting\Backfill\LegacyBackfillOperationFingerprint;
use App\Accounting\Exception\LegacySourceIdentityConflict;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyBackfillBatchStatus;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\LegacyBackfillBatch;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\Accounting\LegacyBackfillBatchItemRepository;
use App\Repository\Accounting\LegacyBackfillBatchRepository;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class LegacyBackfillBatchWriter
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private LegacyBackfillBatchRepository $batches,
        private LegacyBackfillBatchItemRepository $items,
        private LegacyBackfillOperationApplier $applier,
    ) {
    }

    /**
     * @param list<array{source_type: string, source_id: int, source_sha256: string, operation_sha256: string}> $operations
     */
    public function prepare(Weg $weg, AccountingPeriod $period, string $planSha256, string $mappingVersion, array $operations): LegacyBackfillBatch
    {
        $actor = $this->actor();
        if (null === $weg->getId() || null === $period->getId() || !$this->sameWeg($weg, $period->getWeg())) {
            throw new \InvalidArgumentException('Persisted, matching WEG and accounting period are required.');
        }
        foreach ([$planSha256, $mappingVersion] as $hash) {
            if (1 !== preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new \InvalidArgumentException('Backfill plan and mapping version must be SHA-256 hashes.');
            }
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        $this->assertUniqueOperations($operations);

        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($weg, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($period, LockMode::PESSIMISTIC_WRITE);
            $batch = $this->batches->forPlan($weg, $period, $planSha256);
            if (null === $batch) {
                $batch = new LegacyBackfillBatch($weg, $period, $planSha256, $mappingVersion, $actor, new \DateTimeImmutable());
                $this->entityManager->persist($batch);
                $this->entityManager->flush();
            } elseif ($batch->getMappingVersion() !== $mappingVersion) {
                throw new LegacySourceIdentityConflict('The existing plan hash is associated with another mapping version.');
            }
            if (LegacyBackfillBatchStatus::Completed === $batch->getStatus()) {
                $connection->commit();

                return $batch;
            }
            $batch->resume(new \DateTimeImmutable());
            if ([] === $operations) {
                $batch->finish(new \DateTimeImmutable());
            }
            foreach ($operations as $operation) {
                $existing = $this->items->forSource($batch, $operation['source_type'], $operation['source_id']);
                if (null !== $existing) {
                    if ($existing->getSourceSha256() !== $operation['source_sha256'] || $existing->getOperationSha256() !== $operation['operation_sha256']) {
                        throw new LegacySourceIdentityConflict('A resumed source row differs from its approved operation.');
                    }
                    continue;
                }
                $this->entityManager->persist(new LegacyBackfillBatchItem($batch, $operation['source_type'], $operation['source_id'], $operation['source_sha256'], $operation['operation_sha256'], new \DateTimeImmutable()));
            }
            $this->entityManager->flush();
            $connection->commit();

            return $batch;
        } catch (\Throwable $exception) {
            $this->rollBackAndDetach();
            throw $exception;
        }
    }

    /**
     * @param array<string, array<string, mixed>> $approvedOperations keyed by "source_type:source_id"
     *
     * @return array{applied: int, rejected: int, remaining: int, batch_status: string}
     */
    public function processNext(LegacyBackfillBatch $batch, array $approvedOperations, int $limit): array
    {
        if ($limit < 1 || $limit > 500 || null === $batch->getId()) {
            throw new \InvalidArgumentException('A persisted batch and size between 1 and 500 are required.');
        }
        $actor = $this->actor();
        $weg = $batch->getWeg();
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        if (LegacyBackfillBatchStatus::Completed === $batch->getStatus()) {
            return ['applied' => 0, 'rejected' => 0, 'remaining' => 0, 'batch_status' => LegacyBackfillBatchStatus::Completed->value];
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($weg, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($batch->getPeriod(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($batch, LockMode::PESSIMISTIC_WRITE);
            $batch->resume(new \DateTimeImmutable());
            $pending = $this->items->pending($batch, $limit);
            $applied = 0;
            $rejected = 0;
            foreach ($pending as $item) {
                $this->entityManager->lock($item, LockMode::PESSIMISTIC_WRITE);
                $key = $item->getSourceType() . ':' . $item->getSourceId();
                $operation = $approvedOperations[$key] ?? null;
                if (!\is_array($operation)
                    || !\is_string($operation['operation_sha256'] ?? null)
                    || !hash_equals($item->getOperationSha256(), $operation['operation_sha256'])
                    || !hash_equals($item->getOperationSha256(), LegacyBackfillOperationFingerprint::hash($operation))
                    || !\is_string($operation['source_sha256'] ?? null)
                    || !hash_equals($item->getSourceSha256(), $operation['source_sha256'])) {
                    $item->reject('approved_operation_changed', new \DateTimeImmutable());
                    ++$rejected;
                    continue;
                }
                $result = $this->applier->apply($item, $operation, $actor);
                if ($result->applied) {
                    $item->apply((string) $result->targetEntity, (int) $result->targetId, new \DateTimeImmutable());
                    ++$applied;
                } else {
                    $item->reject((string) $result->reasonCode, new \DateTimeImmutable());
                    ++$rejected;
                }
            }
            $this->entityManager->flush();
            $remaining = \count($this->items->pending($batch, 500));
            if (0 === $remaining) {
                $batch->finish(new \DateTimeImmutable());
            }
            $this->entityManager->flush();
            $connection->commit();

            return ['applied' => $applied, 'rejected' => $rejected, 'remaining' => $remaining, 'batch_status' => $batch->getStatus()->value];
        } catch (\Throwable $exception) {
            $this->rollBackAndDetach();
            throw $exception;
        }
    }

    /** @param list<array{source_type: string, source_id: int, source_sha256: string, operation_sha256: string}> $operations */
    private function assertUniqueOperations(array $operations): void
    {
        $seen = [];
        foreach ($operations as $operation) {
            if (1 !== preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $operation['source_type']) || $operation['source_id'] <= 0) {
                throw new \InvalidArgumentException('Approved source identity is invalid.');
            }
            foreach ([$operation['source_sha256'], $operation['operation_sha256']] as $hash) {
                if (1 !== preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                    throw new \InvalidArgumentException('Approved operation hashes must be SHA-256 values.');
                }
            }
            $key = $operation['source_type'] . ':' . $operation['source_id'];
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('Approved source identities must be unique within a batch.');
            }
            $seen[$key] = true;
        }
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function actor(): User
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted user is required to prepare or resume a backfill batch.');
        }

        return $actor;
    }

    private function rollBackAndDetach(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        if ($this->entityManager->isOpen()) {
            $this->entityManager->clear();
        }
    }
}
