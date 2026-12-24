<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\BankTransactionConflict;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Entity\Accounting\BankAccount;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\EvidenceReference;
use App\Entity\User;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\Accounting\BankTransactionRepository;
use App\Security\LegacyWegAccess;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class BankTransactionService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private WegMembershipAccess $wegAccess,
        private LegacyWegAccess $legacyAccess,
        private BankTransactionRepository $transactions,
    ) {
    }

    public function recordImportRow(
        BankAccount $account,
        BankTransactionSource $source,
        string $sourceSha256,
        string $sourceRowKey,
        Money $amount,
        \DateTimeImmutable $bookingDate,
        ?\DateTimeImmutable $valueDate,
        ?string $bankReference,
        ?string $counterpartyName,
        ?string $remittanceInformation,
        ?EvidenceReference $evidenceReference,
        ?Zahlung $legacyPayment = null,
    ): BankTransaction {
        $actor = $this->actor();
        $weg = $account->getWeg();
        if (null === $account->getId() || null === $weg->getId()) {
            throw new \InvalidArgumentException('A persisted bank account and WEG are required.');
        }
        if (null !== $evidenceReference && null === $evidenceReference->getId()) {
            throw new \InvalidArgumentException('Evidence reference must be persisted before importing a bank row.');
        }
        if (null !== $legacyPayment) {
            if (null === $legacyPayment->getId() || $legacyPayment->isSimulation()) {
                throw new \DomainException('Only persisted, non-simulation legacy payments may be linked.');
            }
            $paymentWeg = $this->legacyAccess->assertAllowed(LegacyWegSource::Zahlung, $legacyPayment->getId(), AccountingPermission::Write);
            if (!$this->sameWeg($weg, $paymentWeg)) {
                throw new \DomainException('Bank account and explicitly assigned legacy payment must belong to the same WEG.');
            }
        }
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);

        $candidate = new BankTransaction(
            $account,
            $source,
            $sourceSha256,
            $sourceRowKey,
            $amount,
            $bookingDate,
            $valueDate,
            $bankReference,
            $counterpartyName,
            $remittanceInformation,
            $evidenceReference,
            $legacyPayment,
            new \DateTimeImmutable(),
            $actor,
        );
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($weg, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($account, LockMode::PESSIMISTIC_WRITE);
            $existing = $this->transactions->forImportRow($account, $source, $sourceSha256, $candidate->getSourceRowKey());
            if (null !== $existing) {
                if (!$existing->matchesPayload($candidate)) {
                    throw new BankTransactionConflict('Import source row already exists with different transaction data.');
                }
                $connection->commit();

                return $existing;
            }
            $this->entityManager->persist($candidate);
            $this->entityManager->flush();
            $connection->commit();

            return $candidate;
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
            throw new AccessDeniedException('A persisted user is required to import bank transactions.');
        }

        return $actor;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
