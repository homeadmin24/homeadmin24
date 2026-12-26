<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\EvidenceSourceType;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Accounting\EvidenceReference;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\Accounting\AccountingEntryEvidenceRepository;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class AccountingEntryEvidenceService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private AccountingEntryEvidenceRepository $links,
    ) {
    }

    public function record(
        AccountingEntry $entry,
        AccountingEntryField $field,
        EvidenceSourceType $sourceType,
        ?DocumentVersion $documentVersion,
        ?string $locator,
        ?string $extractedValue,
        ?string $extractionMethod,
        ?string $methodVersion,
        ?int $confidenceBasisPoints,
        ?string $sourceSha256,
        ?string $absenceReason,
    ): AccountingEntryEvidence {
        $actor = $this->actor();
        $weg = $entry->getWeg();
        if (null === $entry->getId() || null === $weg->getId()) {
            throw new \InvalidArgumentException('A persisted accounting entry and WEG are required for evidence.');
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        if (null !== $documentVersion && null === $documentVersion->getId()) {
            throw new \InvalidArgumentException('Evidence must reference a persisted document version.');
        }

        return $this->withEntryLock($entry, function () use ($entry, $field, $sourceType, $documentVersion, $locator, $extractedValue, $extractionMethod, $methodVersion, $confidenceBasisPoints, $sourceSha256, $absenceReason, $actor, $weg): AccountingEntryEvidence {
            $reference = new EvidenceReference(
                $weg,
                $sourceType,
                $documentVersion,
                $locator,
                $extractedValue,
                $extractionMethod,
                $methodVersion,
                $confidenceBasisPoints,
                $sourceSha256,
                $absenceReason,
                $actor,
                new \DateTimeImmutable(),
            );
            $this->entityManager->persist($reference);
            $this->entityManager->flush();
            $link = new AccountingEntryEvidence($entry, $reference, $field, new \DateTimeImmutable());
            $this->entityManager->persist($link);
            $this->entityManager->flush();

            return $link;
        });
    }

    public function attach(AccountingEntry $entry, EvidenceReference $reference, AccountingEntryField $field): AccountingEntryEvidence
    {
        if (null === $entry->getId() || null === $reference->getId()) {
            throw new \InvalidArgumentException('Persisted accounting entries and evidence references are required.');
        }
        if (!$this->sameWeg($entry->getWeg(), $reference->getWeg())) {
            throw new \DomainException('Accounting entry and evidence reference must belong to the same WEG.');
        }
        $this->wegAccess->assertAllowed($entry->getWeg(), AccountingPermission::Write);

        return $this->withEntryLock($entry, function () use ($entry, $reference, $field): AccountingEntryEvidence {
            $existing = $this->links->forField($entry, $field, $reference);
            if (null !== $existing) {
                return $existing;
            }
            $link = new AccountingEntryEvidence($entry, $reference, $field, new \DateTimeImmutable());
            $this->entityManager->persist($link);
            $this->entityManager->flush();

            return $link;
        });
    }

    /** @param callable(): AccountingEntryEvidence $operation */
    private function withEntryLock(AccountingEntry $entry, callable $operation): AccountingEntryEvidence
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $weg = $entry->getWeg();
            $period = $entry->getPeriod();
            $this->entityManager->lock($weg, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($period, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($period);
            $this->entityManager->lock($entry, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entry);
            if (AccountingPeriodStatus::Closed === $period->getStatus()) {
                throw new \DomainException('Evidence cannot be added to a closed accounting period.');
            }
            $result = $operation();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function actor(): User
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted user is required to record accounting evidence.');
        }

        return $actor;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
