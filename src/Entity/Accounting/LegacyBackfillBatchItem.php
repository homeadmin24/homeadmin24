<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\LegacyBackfillItemStatus;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'legacy_backfill_batch_item')]
#[ORM\UniqueConstraint(name: 'UNIQ_BACKFILL_ITEM_SOURCE', columns: ['batch_id', 'source_type', 'source_id'])]
#[ORM\Index(name: 'IDX_BACKFILL_ITEM_STATUS', columns: ['batch_id', 'status', 'id'])]
class LegacyBackfillBatchItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: LegacyBackfillBatch::class)]
    #[ORM\JoinColumn(name: 'batch_id', nullable: false, onDelete: 'CASCADE')]
    private LegacyBackfillBatch $batch;

    #[ORM\Column(name: 'source_type', type: 'string', length: 20)]
    private string $sourceType;

    #[ORM\Column(name: 'source_id', type: 'integer')]
    private int $sourceId;

    #[ORM\Column(name: 'source_sha256', type: 'string', length: 64)]
    private string $sourceSha256;

    #[ORM\Column(name: 'operation_sha256', type: 'string', length: 64)]
    private string $operationSha256;

    #[ORM\Column(type: 'string', length: 20, enumType: LegacyBackfillItemStatus::class)]
    private LegacyBackfillItemStatus $status = LegacyBackfillItemStatus::Pending;

    #[ORM\Column(name: 'target_entity', type: 'string', length: 40, nullable: true)]
    private ?string $targetEntity = null;

    #[ORM\Column(name: 'target_id', type: 'integer', nullable: true)]
    private ?int $targetId = null;

    #[ORM\Column(name: 'reason_code', type: 'string', length: 80, nullable: true)]
    private ?string $reasonCode = null;

    #[ORM\Column(type: 'integer')]
    private int $attempts = 0;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'processed_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    public function __construct(LegacyBackfillBatch $batch, string $sourceType, int $sourceId, string $sourceSha256, string $operationSha256, \DateTimeImmutable $at)
    {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $sourceType) || $sourceId <= 0) {
            throw new \InvalidArgumentException('A valid source type and positive ID are required.');
        }
        foreach ([$sourceSha256, $operationSha256] as $hash) {
            if (1 !== preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                throw new \InvalidArgumentException('Backfill item hashes must be SHA-256 values.');
            }
        }

        $this->batch = $batch;
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->sourceSha256 = $sourceSha256;
        $this->operationSha256 = $operationSha256;
        $this->createdAt = $at;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBatch(): LegacyBackfillBatch
    {
        return $this->batch;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getSourceId(): int
    {
        return $this->sourceId;
    }

    public function getSourceSha256(): string
    {
        return $this->sourceSha256;
    }

    public function getOperationSha256(): string
    {
        return $this->operationSha256;
    }

    public function getStatus(): LegacyBackfillItemStatus
    {
        return $this->status;
    }

    public function getTargetEntity(): ?string
    {
        return $this->targetEntity;
    }

    public function getTargetId(): ?int
    {
        return $this->targetId;
    }

    public function getReasonCode(): ?string
    {
        return $this->reasonCode;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getProcessedAt(): ?\DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function apply(string $targetEntity, int $targetId, \DateTimeImmutable $at): void
    {
        if (LegacyBackfillItemStatus::Pending !== $this->status || !preg_match('/^[A-Z][A-Za-z0-9]{0,39}$/D', $targetEntity) || $targetId <= 0) {
            throw new \DomainException('Only pending items can be applied to a valid target.');
        }
        $this->status = LegacyBackfillItemStatus::Applied;
        $this->targetEntity = $targetEntity;
        $this->targetId = $targetId;
        $this->processedAt = $at;
        ++$this->attempts;
    }

    public function reject(string $reasonCode, \DateTimeImmutable $at): void
    {
        $reasonCode = mb_trim($reasonCode);
        if (LegacyBackfillItemStatus::Pending !== $this->status || 1 !== preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $reasonCode)) {
            throw new \DomainException('Only pending items can be rejected with a safe reason code.');
        }
        $this->status = LegacyBackfillItemStatus::Rejected;
        $this->reasonCode = $reasonCode;
        $this->processedAt = $at;
        ++$this->attempts;
    }
}
