<?php

declare(strict_types=1);

namespace App\Repository\Accounting;

use App\Accounting\Value\AccountingEntryField;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryEvidence;
use App\Entity\Accounting\EvidenceReference;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccountingEntryEvidence> */
class AccountingEntryEvidenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountingEntryEvidence::class);
    }

    public function forField(AccountingEntry $entry, AccountingEntryField $field, EvidenceReference $reference): ?AccountingEntryEvidence
    {
        return $this->findOneBy(['entry' => $entry, 'field' => $field, 'evidenceReference' => $reference]);
    }
}
