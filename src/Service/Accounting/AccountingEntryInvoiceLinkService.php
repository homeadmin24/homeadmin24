<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\LegacySourceIdentityConflict;
use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Rechnung;
use App\Repository\Accounting\AccountingEntryInvoiceLinkRepository;
use App\Security\LegacyWegAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AccountingEntryInvoiceLinkService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacyWegAccess $legacyAccess,
        private AccountingEntryInvoiceLinkRepository $links,
    ) {
    }

    public function linkInvoice(AccountingEntry $entry, Rechnung $invoice, AccountingEntryInvoiceLinkRole $role, string $positionKey, ?int $allocatedAmountMinorUnits = null): AccountingEntryInvoiceLink
    {
        $invoiceWeg = $this->legacyAccess->assertAllowed(LegacyWegSource::Rechnung, $invoice->getId(), AccountingPermission::Write);
        if ($entry->getWeg() !== $invoiceWeg && (null === $invoiceWeg->getId() || $entry->getWeg()->getId() !== $invoiceWeg->getId())) {
            throw new \DomainException('Invoice and accounting entry must have the same explicit WEG assignment.');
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
                throw new \DomainException('Invoice links cannot be changed in a closed accounting period.');
            }
            $existing = $this->links->forPosition($invoice, mb_trim($positionKey));
            if (null !== $existing) {
                if (!$existing->matches($entry, $invoiceWeg, $invoice, $role, $allocatedAmountMinorUnits)) {
                    throw new LegacySourceIdentityConflict('Invoice position key already points to a different entry or value.');
                }
                $connection->commit();

                return $existing;
            }
            $link = new AccountingEntryInvoiceLink($entry, $invoiceWeg, $invoice, $role, $positionKey, $allocatedAmountMinorUnits, new \DateTimeImmutable());
            $this->entityManager->persist($link);
            $this->entityManager->flush();
            $connection->commit();

            return $link;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
