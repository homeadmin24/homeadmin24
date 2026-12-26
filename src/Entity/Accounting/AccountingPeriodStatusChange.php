<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\AccountingPeriodStatus;
use App\Entity\User;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounting_period_status_change')]
#[ORM\Index(name: 'IDX_PERIOD_STATUS_CHANGE_PERIOD_TIME', columns: ['accounting_period_id', 'changed_at'])]
#[ORM\Index(name: 'IDX_PERIOD_STATUS_CHANGE_ACTOR', columns: ['actor_id'])]
class AccountingPeriodStatusChange
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccountingPeriod::class)]
    #[ORM\JoinColumn(name: 'accounting_period_id', nullable: false, onDelete: 'CASCADE')]
    private AccountingPeriod $period;

    #[ORM\Column(name: 'from_status', type: 'string', length: 20, enumType: AccountingPeriodStatus::class)]
    private AccountingPeriodStatus $fromStatus;

    #[ORM\Column(name: 'to_status', type: 'string', length: 20, enumType: AccountingPeriodStatus::class)]
    private AccountingPeriodStatus $toStatus;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'actor_id', nullable: false, onDelete: 'RESTRICT')]
    private User $actor;

    #[ORM\Column(name: 'changed_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $changedAt;

    #[ORM\Column(type: 'string', length: 1000)]
    private string $reason;

    public function __construct(AccountingPeriod $period, AccountingPeriodStatus $fromStatus, AccountingPeriodStatus $toStatus, User $actor, \DateTimeImmutable $changedAt, string $reason)
    {
        $reason = mb_trim($reason);
        if ('' === $reason || mb_strlen($reason) > 1000) {
            throw new \InvalidArgumentException('Status change reason must contain 1 to 1000 characters.');
        }
        $this->period = $period;
        $this->fromStatus = $fromStatus;
        $this->toStatus = $toStatus;
        $this->actor = $actor;
        $this->changedAt = $changedAt;
        $this->reason = $reason;
    }

    public function getFromStatus(): AccountingPeriodStatus
    {
        return $this->fromStatus;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPeriod(): AccountingPeriod
    {
        return $this->period;
    }

    public function getToStatus(): AccountingPeriodStatus
    {
        return $this->toStatus;
    }

    public function getChangedAt(): \DateTimeImmutable
    {
        return $this->changedAt;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    public function getActor(): User
    {
        return $this->actor;
    }
}
