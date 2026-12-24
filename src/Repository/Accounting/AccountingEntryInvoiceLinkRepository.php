<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Rechnung;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccountingEntryInvoiceLink> */
class AccountingEntryInvoiceLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountingEntryInvoiceLink::class);
    }

    public function forPosition(Rechnung $invoice, string $positionKey): ?AccountingEntryInvoiceLink
    {
        return $this->findOneBy(['invoice' => $invoice, 'positionKey' => $positionKey]);
    }
}
