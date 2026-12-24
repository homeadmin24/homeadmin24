<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\AccountingPeriodStatus;
use App\Entity\Weg;
use App\Repository\Accounting\AccountingPeriodRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: AccountingPeriodRepository::class)]
#[ORM\Table(name: 'accounting_period')]
#[ORM\UniqueConstraint(name: 'UNIQ_ACCOUNTING_PERIOD_WEG_RANGE', columns: ['weg_id', 'start_date', 'end_date'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_PERIOD_WEG_STATUS_START', columns: ['weg_id', 'status', 'start_date'])]
class AccountingPeriod
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    #[ORM\Column(name: 'start_date', type: 'date_immutable')]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(name: 'end_date', type: 'date_immutable')]
    private \DateTimeImmutable $endDate;

    #[ORM\Column(type: 'string', length: 20, enumType: AccountingPeriodStatus::class)]
    private AccountingPeriodStatus $status = AccountingPeriodStatus::Open;

    #[ORM\Column(name: 'locked_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lockedAt = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'integer')]
    private int $revision = 1;

    public function __construct(
        Weg $weg,
        \DateTimeImmutable $startDate,
        \DateTimeImmutable $endDate,
        ?\DateTimeImmutable $createdAt = null,
        ?\DateTimeImmutable $lockedAt = null,
    ) {
        $startDate = $startDate->setTime(0, 0);
        $endDate = $endDate->setTime(0, 0);
        if ($endDate < $startDate) {
            throw new \InvalidArgumentException('Accounting period end must not precede its start.');
        }

        $this->weg = $weg;
        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->lockedAt = $lockedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getStartDate(): \DateTimeImmutable
    {
        return $this->startDate;
    }

    public function getEndDate(): \DateTimeImmutable
    {
        return $this->endDate;
    }

    public function getStatus(): AccountingPeriodStatus
    {
        return $this->status;
    }

    public function getLockedAt(): ?\DateTimeImmutable
    {
        return $this->lockedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function changeStatus(AccountingPeriodStatus $next, \DateTimeImmutable $at): AccountingPeriodStatus
    {
        $allowed = match ($this->status) {
            AccountingPeriodStatus::Open => [AccountingPeriodStatus::Reconciliation],
            AccountingPeriodStatus::Reconciliation => [AccountingPeriodStatus::Open, AccountingPeriodStatus::Ready],
            AccountingPeriodStatus::Ready => [AccountingPeriodStatus::Reconciliation, AccountingPeriodStatus::Closed],
            AccountingPeriodStatus::Closed => [],
        };
        if (!\in_array($next, $allowed, true)) {
            throw new \DomainException(\sprintf('Accounting period cannot move from %s to %s.', $this->status->value, $next->value));
        }

        $previous = $this->status;
        $this->status = $next;
        $this->lockedAt = AccountingPeriodStatus::Closed === $next ? $at : null;
        ++$this->revision;

        return $previous;
    }
}
