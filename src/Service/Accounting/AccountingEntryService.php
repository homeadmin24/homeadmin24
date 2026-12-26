<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryRevision;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Dienstleister;
use App\Entity\User;
use App\Entity\Weg;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class AccountingEntryService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
    ) {
    }

    public function create(
        Weg $weg,
        AccountingPeriod $period,
        Money $amount,
        AccountingCategory $category,
        AccountingEntryType $entryType,
        \DateTimeImmutable $bookingDate,
        ?\DateTimeImmutable $serviceStart,
        ?\DateTimeImmutable $serviceEnd,
        ?Dienstleister $dienstleister,
        string $sourceType,
        ?int $confidenceBasisPoints,
        string $reason,
    ): AccountingEntry {
        $actor = $this->actor();
        $this->wegAccess->assertAllowed($weg, \App\Accounting\Value\AccountingPermission::Write);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($period, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($period);
            if ($period->getWeg() !== $weg && $period->getWeg()->getId() !== $weg->getId()) {
                throw new \DomainException('Accounting entry and period must belong to the same WEG.');
            }
            if (AccountingPeriodStatus::Closed === $period->getStatus()) {
                throw new \DomainException('Entries cannot be created in a closed accounting period.');
            }
            $at = new \DateTimeImmutable();
            $entry = new AccountingEntry($weg, $period, $amount, $category, $entryType, $bookingDate, $serviceStart, $serviceEnd, $dienstleister, $sourceType, $confidenceBasisPoints, $at);
            $this->entityManager->persist($entry);
            $this->entityManager->flush();
            $this->entityManager->persist(new AccountingEntryRevision($entry, $actor, $at, $reason));
            $this->entityManager->flush();
            $connection->commit();

            return $entry;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    public function amend(AccountingEntry $entry, Money $amount, AccountingCategory $category, AccountingEntryType $entryType, \DateTimeImmutable $bookingDate, ?\DateTimeImmutable $serviceStart, ?\DateTimeImmutable $serviceEnd, ?Dienstleister $dienstleister, string $sourceType, ?int $confidenceBasisPoints, string $reason): AccountingEntryRevision
    {
        return $this->mutate($entry, $reason, static function (AccountingEntry $target, User $actor, \DateTimeImmutable $at, string $changeReason) use ($amount, $category, $entryType, $bookingDate, $serviceStart, $serviceEnd, $dienstleister, $sourceType, $confidenceBasisPoints): AccountingEntryRevision {
            $target->amend($amount, $category, $entryType, $bookingDate, $serviceStart, $serviceEnd, $dienstleister, $sourceType, $confidenceBasisPoints, $at);

            return new AccountingEntryRevision($target, $actor, $at, $changeReason);
        });
    }

    public function review(AccountingEntry $entry, ReviewStatus $status, string $reason): AccountingEntryRevision
    {
        return $this->mutate($entry, $reason, static function (AccountingEntry $target, User $actor, \DateTimeImmutable $at, string $changeReason) use ($status): AccountingEntryRevision {
            $target->review($status, $at);

            return new AccountingEntryRevision($target, $actor, $at, $changeReason);
        });
    }

    /** @param callable(AccountingEntry, User, \DateTimeImmutable, string): AccountingEntryRevision $change */
    private function mutate(AccountingEntry $entry, string $reason, callable $change): AccountingEntryRevision
    {
        $actor = $this->actor();
        $this->wegAccess->assertAllowed($entry->getWeg(), \App\Accounting\Value\AccountingPermission::Write);
        $reason = mb_trim($reason);
        if ('' === $reason || mb_strlen($reason) > 1000) {
            throw new \InvalidArgumentException('Revision reason must contain 1 to 1000 characters.');
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($entry->getPeriod(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entry->getPeriod());
            $this->entityManager->lock($entry, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entry);
            $at = new \DateTimeImmutable();
            $revision = $change($entry, $actor, $at, $reason);
            $this->entityManager->persist($revision);
            $this->entityManager->flush();
            $connection->commit();

            return $revision;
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
            throw new AccessDeniedException('A persisted user is required for accounting entry changes.');
        }

        return $actor;
    }
}
