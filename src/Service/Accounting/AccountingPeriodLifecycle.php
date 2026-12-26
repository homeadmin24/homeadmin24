<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\AccountingPeriodNotReady;
use App\Accounting\Value\AccountingPeriodReadiness;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\AccountingPeriodStatusChange;
use App\Entity\User;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class AccountingPeriodLifecycle
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private AccountingPeriodReadiness $readiness,
    ) {
    }

    public function transition(AccountingPeriod $period, AccountingPeriodStatus $next, string $reason): AccountingPeriodStatusChange
    {
        $this->wegAccess->assertAllowed($period->getWeg(), AccountingPermission::Write);
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted user is required for an audited status change.');
        }
        $reason = mb_trim($reason);
        if ('' === $reason || mb_strlen($reason) > 1000) {
            throw new \InvalidArgumentException('Status change reason must contain 1 to 1000 characters.');
        }
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // The WEG lock keeps bank allocations out while completeness is being checked.
            $this->entityManager->lock($period->getWeg(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($period, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($period);
            // Closing is final, and entries may have changed since the period was marked ready.
            if (\in_array($next, [AccountingPeriodStatus::Ready, AccountingPeriodStatus::Closed], true)) {
                $blockers = $this->readiness->blockers($period);
                if ([] !== $blockers) {
                    throw new AccountingPeriodNotReady(implode(' ', $blockers));
                }
            }
            $changedAt = new \DateTimeImmutable();
            $from = $period->changeStatus($next, $changedAt);
            $change = new AccountingPeriodStatusChange($period, $from, $next, $actor, $changedAt, $reason);
            $this->entityManager->persist($change);
            $this->entityManager->flush();
            $connection->commit();

            return $change;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
