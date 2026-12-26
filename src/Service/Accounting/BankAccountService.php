<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\BankAccountConflict;
use App\Accounting\Value\AccountingPermission;
use App\Entity\Accounting\BankAccount;
use App\Entity\BankkontoTyp;
use App\Entity\User;
use App\Entity\Weg;
use App\Repository\Accounting\BankAccountRepository;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class BankAccountService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private BankAccountRepository $accounts,
    ) {
    }

    public function create(Weg $weg, BankkontoTyp $accountType, string $accountIdentifier, ?string $label = null): BankAccount
    {
        $actor = $this->actor();
        if (null === $weg->getId()) {
            throw new \InvalidArgumentException('A persisted WEG is required for a bank account.');
        }
        $identityHash = BankAccount::fingerprint($accountIdentifier);
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($weg, LockMode::PESSIMISTIC_WRITE);
            $existing = $this->accounts->forIdentity($weg, $identityHash);
            if (null !== $existing) {
                if ($existing->getAccountType() !== $accountType) {
                    throw new BankAccountConflict('A bank account identity cannot be reassigned to another account type.');
                }
                $connection->commit();

                return $existing;
            }
            $account = new BankAccount($weg, $accountType, $identityHash, $label, new \DateTimeImmutable(), $actor);
            $this->entityManager->persist($account);
            $this->entityManager->flush();
            $connection->commit();

            return $account;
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
            throw new AccessDeniedException('A persisted user is required to create a bank account.');
        }

        return $actor;
    }
}
