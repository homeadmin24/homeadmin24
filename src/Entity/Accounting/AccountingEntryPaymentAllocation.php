<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\Money;
use App\Accounting\Value\SettlementAllocationStatus;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounting_entry_payment_allocation')]
#[ORM\Index(name: 'IDX_PAYMENT_ALLOCATION_WEG_STATUS', columns: ['weg_id', 'status'])]
#[ORM\Index(name: 'IDX_PAYMENT_ALLOCATION_ENTRY_STATUS', columns: ['accounting_entry_id', 'status'])]
#[ORM\Index(name: 'IDX_PAYMENT_ALLOCATION_TRANSACTION_STATUS', columns: ['bank_transaction_id', 'status'])]
#[ORM\Index(name: 'IDX_PAYMENT_ALLOCATION_SUPERSEDES', columns: ['supersedes_id'])]
#[ORM\Index(name: 'IDX_PAYMENT_ALLOCATION_AUTHOR', columns: ['created_by_id'])]
#[ORM\Index(name: 'IDX_PAYMENT_ALLOCATION_REVIEWER', columns: ['reviewed_by_id'])]
class AccountingEntryPaymentAllocation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccountingEntry::class)]
    #[ORM\JoinColumn(name: 'accounting_entry_id', nullable: false, onDelete: 'RESTRICT')]
    private AccountingEntry $entry;

    #[ORM\ManyToOne(targetEntity: BankTransaction::class)]
    #[ORM\JoinColumn(name: 'bank_transaction_id', nullable: false, onDelete: 'RESTRICT')]
    private BankTransaction $bankTransaction;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'RESTRICT')]
    private Weg $weg;

    /** Signed amount in bank movement direction, never absolute-valued. */
    #[ORM\Column(name: 'bank_amount_minor_units', type: 'bigint')]
    private string $bankAmountMinorUnits;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency = 'EUR';

    #[ORM\Column(type: 'string', length: 20, enumType: SettlementAllocationStatus::class)]
    private SettlementAllocationStatus $status = SettlementAllocationStatus::Proposed;

    #[ORM\Column(type: 'integer')]
    private int $revision = 1;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'supersedes_id', nullable: true, onDelete: 'RESTRICT')]
    private ?self $supersedes;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'reviewed_by_id', nullable: true, onDelete: 'RESTRICT')]
    private ?User $reviewedBy = null;

    #[ORM\Column(name: 'reviewed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    public function __construct(
        AccountingEntry $entry,
        BankTransaction $bankTransaction,
        Money $bankAmount,
        User $createdBy,
        \DateTimeImmutable $createdAt,
        ?self $supersedes = null,
    ) {
        if (!$this->sameWeg($entry->getWeg(), $bankTransaction->getWeg())) {
            throw new \DomainException('Settlement entry and bank transaction must belong to the same WEG.');
        }
        if (0 === $bankAmount->minorUnits()) {
            throw new \InvalidArgumentException('Settlement allocation must not be zero.');
        }
        if (0 === $bankTransaction->getAmount()->minorUnits()
            || ($bankAmount->minorUnits() < 0) !== ($bankTransaction->getAmount()->minorUnits() < 0)) {
            throw new \DomainException('Settlement allocation must preserve the bank transaction sign.');
        }
        if (null !== $supersedes && (!$this->sameBankTransaction($supersedes->getBankTransaction(), $bankTransaction)
            || !$this->sameEntry($supersedes->getEntry(), $entry))) {
            throw new \DomainException('A superseding allocation must replace the same entry and bank transaction.');
        }

        $this->entry = $entry;
        $this->bankTransaction = $bankTransaction;
        $this->weg = $entry->getWeg();
        $this->bankAmountMinorUnits = (string) $bankAmount->minorUnits();
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt;
        $this->supersedes = $supersedes;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEntry(): AccountingEntry
    {
        return $this->entry;
    }

    public function getBankTransaction(): BankTransaction
    {
        return $this->bankTransaction;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getBankAmount(): Money
    {
        return Money::fromMinorUnits((int) $this->bankAmountMinorUnits);
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): SettlementAllocationStatus
    {
        return $this->status;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getSupersedes(): ?self
    {
        return $this->supersedes;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReviewedBy(): ?User
    {
        return $this->reviewedBy;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function review(SettlementAllocationStatus $status, User $reviewer, \DateTimeImmutable $at): void
    {
        if (SettlementAllocationStatus::Proposed !== $this->status) {
            throw new \DomainException('Only proposed settlement allocations can be reviewed.');
        }
        if (!\in_array($status, [SettlementAllocationStatus::Confirmed, SettlementAllocationStatus::Rejected], true)) {
            throw new \InvalidArgumentException('A proposed allocation must be confirmed or rejected.');
        }

        $this->status = $status;
        $this->reviewedBy = $reviewer;
        $this->reviewedAt = $at;
        ++$this->revision;
    }

    public function supersede(User $reviewer, \DateTimeImmutable $at): void
    {
        if (SettlementAllocationStatus::Confirmed !== $this->status) {
            throw new \DomainException('Only confirmed allocations can be superseded.');
        }

        $this->status = SettlementAllocationStatus::Superseded;
        $this->reviewedBy = $reviewer;
        $this->reviewedAt = $at;
        ++$this->revision;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function sameBankTransaction(BankTransaction $left, BankTransaction $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function sameEntry(AccountingEntry $left, AccountingEntry $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
