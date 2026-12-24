<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\AccountingEntryField;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounting_entry_evidence')]
#[ORM\UniqueConstraint(name: 'UNIQ_ACCOUNTING_ENTRY_EVIDENCE_FIELD_SOURCE', columns: ['accounting_entry_id', 'field_key', 'evidence_reference_id'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_ENTRY_EVIDENCE_WEG_FIELD', columns: ['weg_id', 'field_key'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_ENTRY_EVIDENCE_REFERENCE', columns: ['evidence_reference_id'])]
class AccountingEntryEvidence
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccountingEntry::class)]
    #[ORM\JoinColumn(name: 'accounting_entry_id', nullable: false, onDelete: 'CASCADE')]
    private AccountingEntry $entry;

    #[ORM\ManyToOne(targetEntity: EvidenceReference::class)]
    #[ORM\JoinColumn(name: 'evidence_reference_id', nullable: false, onDelete: 'RESTRICT')]
    private EvidenceReference $evidenceReference;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    #[ORM\Column(name: 'field_key', type: 'string', length: 40, enumType: AccountingEntryField::class)]
    private AccountingEntryField $field;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(AccountingEntry $entry, EvidenceReference $evidenceReference, AccountingEntryField $field, \DateTimeImmutable $createdAt)
    {
        if (!$this->sameWeg($entry->getWeg(), $evidenceReference->getWeg())) {
            throw new \DomainException('Accounting entry and evidence reference must belong to the same WEG.');
        }
        $this->entry = $entry;
        $this->evidenceReference = $evidenceReference;
        $this->weg = $entry->getWeg();
        $this->field = $field;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEntry(): AccountingEntry
    {
        return $this->entry;
    }

    public function getEvidenceReference(): EvidenceReference
    {
        return $this->evidenceReference;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getField(): AccountingEntryField
    {
        return $this->field;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
