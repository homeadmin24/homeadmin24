<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\LegacyBackfillBatchStatus;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'legacy_backfill_batch')]
#[ORM\UniqueConstraint(name: 'UNIQ_BACKFILL_BATCH_PLAN', columns: ['weg_id', 'accounting_period_id', 'plan_sha256'])]
#[ORM\UniqueConstraint(name: 'UNIQ_BACKFILL_BATCH_UUID', columns: ['batch_uuid'])]
#[ORM\Index(name: 'IDX_BACKFILL_BATCH_STATUS', columns: ['weg_id', 'status', 'created_at'])]
#[ORM\Index(name: 'FK_BACKFILL_BATCH_PERIOD', columns: ['accounting_period_id'])]
#[ORM\Index(name: 'FK_BACKFILL_BATCH_APPROVER', columns: ['approved_by_id'])]
class LegacyBackfillBatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'batch_uuid', type: 'string', length: 32)]
    private string $batchUuid;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'RESTRICT')]
    private Weg $weg;

    #[ORM\ManyToOne(targetEntity: AccountingPeriod::class)]
    #[ORM\JoinColumn(name: 'accounting_period_id', nullable: false, onDelete: 'RESTRICT')]
    private AccountingPeriod $period;

    #[ORM\Column(name: 'plan_sha256', type: 'string', length: 64)]
    private string $planSha256;

    #[ORM\Column(name: 'mapping_version', type: 'string', length: 64)]
    private string $mappingVersion;

    #[ORM\Column(type: 'string', length: 20, enumType: LegacyBackfillBatchStatus::class)]
    private LegacyBackfillBatchStatus $status = LegacyBackfillBatchStatus::Running;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'approved_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $approvedBy;

    public function __construct(Weg $weg, AccountingPeriod $period, string $planSha256, string $mappingVersion, User $approvedBy, \DateTimeImmutable $at)
    {
        if (!$this->sameWeg($weg, $period->getWeg())) {
            throw new \DomainException('Backfill batch and accounting period must belong to the same WEG.');
        }
        foreach ([$planSha256, $mappingVersion] as $hash) {
            if (1 !== preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new \InvalidArgumentException('Backfill plan and mapping versions must be SHA-256 hashes.');
            }
        }

        $this->batchUuid = bin2hex(random_bytes(16));
        $this->weg = $weg;
        $this->period = $period;
        $this->planSha256 = $planSha256;
        $this->mappingVersion = $mappingVersion;
        $this->approvedBy = $approvedBy;
        $this->createdAt = $at;
        $this->updatedAt = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBatchUuid(): string
    {
        return $this->batchUuid;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getPeriod(): AccountingPeriod
    {
        return $this->period;
    }

    public function getPlanSha256(): string
    {
        return $this->planSha256;
    }

    public function getMappingVersion(): string
    {
        return $this->mappingVersion;
    }

    public function getStatus(): LegacyBackfillBatchStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getApprovedBy(): User
    {
        return $this->approvedBy;
    }

    public function finish(\DateTimeImmutable $at): void
    {
        if (LegacyBackfillBatchStatus::Completed === $this->status) {
            return;
        }
        $this->status = LegacyBackfillBatchStatus::Completed;
        $this->updatedAt = $at;
    }

    public function interrupt(\DateTimeImmutable $at): void
    {
        if (LegacyBackfillBatchStatus::Completed === $this->status) {
            throw new \DomainException('A completed backfill batch cannot be interrupted.');
        }
        $this->status = LegacyBackfillBatchStatus::Interrupted;
        $this->updatedAt = $at;
    }

    public function resume(\DateTimeImmutable $at): void
    {
        if (LegacyBackfillBatchStatus::Completed === $this->status) {
            throw new \DomainException('A completed backfill batch cannot be resumed.');
        }
        $this->status = LegacyBackfillBatchStatus::Running;
        $this->updatedAt = $at;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
