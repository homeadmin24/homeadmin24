<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Entity\Rechnung;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounting_entry_invoice_link')]
#[ORM\UniqueConstraint(name: 'UNIQ_ACCOUNTING_INVOICE_POSITION', columns: ['rechnung_id', 'position_key'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_INVOICE_LINK_ENTRY', columns: ['accounting_entry_id'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_INVOICE_LINK_WEG', columns: ['weg_id', 'rechnung_id'])]
class AccountingEntryInvoiceLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccountingEntry::class)]
    #[ORM\JoinColumn(name: 'accounting_entry_id', nullable: false, onDelete: 'CASCADE')]
    private AccountingEntry $entry;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    #[ORM\ManyToOne(targetEntity: Rechnung::class)]
    #[ORM\JoinColumn(name: 'rechnung_id', nullable: false, onDelete: 'RESTRICT')]
    private Rechnung $invoice;

    #[ORM\Column(type: 'string', length: 30, enumType: AccountingEntryInvoiceLinkRole::class)]
    private AccountingEntryInvoiceLinkRole $role;

    #[ORM\Column(name: 'position_key', type: 'string', length: 80)]
    private string $positionKey;

    #[ORM\Column(name: 'allocated_amount_minor_units', type: 'bigint', nullable: true)]
    private ?string $allocatedAmountMinorUnits;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(AccountingEntry $entry, Weg $weg, Rechnung $invoice, AccountingEntryInvoiceLinkRole $role, string $positionKey, ?int $allocatedAmountMinorUnits, \DateTimeImmutable $createdAt)
    {
        if (!$this->sameWeg($entry->getWeg(), $weg)) {
            throw new \DomainException('Invoice link and accounting entry must belong to the same WEG.');
        }
        $positionKey = mb_trim($positionKey);
        if ('' === $positionKey || mb_strlen($positionKey) > 80 || 1 !== preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]*$/D', $positionKey)) {
            throw new \InvalidArgumentException('A stable invoice position key of 1 to 80 safe characters is required.');
        }
        $this->entry = $entry;
        $this->weg = $weg;
        $this->invoice = $invoice;
        $this->role = $role;
        $this->positionKey = $positionKey;
        $this->allocatedAmountMinorUnits = null === $allocatedAmountMinorUnits ? null : (string) $allocatedAmountMinorUnits;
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

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getInvoice(): Rechnung
    {
        return $this->invoice;
    }

    public function getRole(): AccountingEntryInvoiceLinkRole
    {
        return $this->role;
    }

    public function getPositionKey(): string
    {
        return $this->positionKey;
    }

    public function getAllocatedAmountMinorUnits(): ?int
    {
        return null === $this->allocatedAmountMinorUnits ? null : (int) $this->allocatedAmountMinorUnits;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function matches(AccountingEntry $entry, Weg $weg, Rechnung $invoice, AccountingEntryInvoiceLinkRole $role, ?int $amount): bool
    {
        return ($this->entry === $entry || (null !== $entry->getId() && $this->entry->getId() === $entry->getId()))
            && ($this->weg === $weg || (null !== $weg->getId() && $this->weg->getId() === $weg->getId()))
            && ($this->invoice === $invoice || (null !== $invoice->getId() && $this->invoice->getId() === $invoice->getId()))
            && $this->role === $role
            && $this->getAllocatedAmountMinorUnits() === $amount;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
