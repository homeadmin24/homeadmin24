<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\ReviewStatus;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

/** Immutable inputs and provenance for a proposed HGA replay. */
#[ORM\Entity]
#[ORM\Table(name: 'accounting_hga_input_snapshot')]
#[ORM\UniqueConstraint(name: 'UNIQ_HGA_INPUT_PERIOD_HASH', columns: ['accounting_period_id', 'sha256'])]
#[ORM\Index(name: 'IDX_HGA_INPUT_WEG_PERIOD', columns: ['weg_id', 'accounting_period_id'])]
#[ORM\Index(name: 'IDX_HGA_INPUT_PERIOD', columns: ['accounting_period_id'])]
#[ORM\Index(name: 'IDX_HGA_INPUT_CREATOR', columns: ['created_by_id'])]
class AccountingHgaInputSnapshot
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'RESTRICT')]
    private Weg $weg;

    #[ORM\ManyToOne(targetEntity: AccountingPeriod::class)]
    #[ORM\JoinColumn(name: 'accounting_period_id', nullable: false, onDelete: 'RESTRICT')]
    private AccountingPeriod $period;

    #[ORM\Column(name: 'schema_version', length: 40)]
    private string $schemaVersion;

    #[ORM\Column(name: 'payload_json', type: 'text')]
    private string $payloadJson;

    #[ORM\Column(name: 'provenance_json', type: 'text')]
    private string $provenanceJson;

    #[ORM\Column(name: 'review_status', length: 20, enumType: ReviewStatus::class)]
    private ReviewStatus $reviewStatus = ReviewStatus::Proposed;

    #[ORM\Column(length: 64, options: ['fixed' => true])]
    private string $sha256;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $provenance
     */
    public function __construct(AccountingPeriod $period, string $schemaVersion, array $payload, array $provenance, User $createdBy, \DateTimeImmutable $createdAt)
    {
        if (null === $period->getId() || null === $period->getWeg()->getId() || null === $createdBy->getId()) {
            throw new \InvalidArgumentException('Persisted period, WEG and capturing user are required.');
        }
        if (!preg_match('/^[a-z][a-z0-9._-]{0,39}$/D', $schemaVersion)) {
            throw new \InvalidArgumentException('A safe schema version of at most 40 characters is required.');
        }
        if ([] === $payload || [] === $provenance) {
            throw new \InvalidArgumentException('Input payload and explicit provenance must not be empty.');
        }
        $this->weg = $period->getWeg();
        $this->period = $period;
        $this->schemaVersion = $schemaVersion;
        $this->payloadJson = self::encode($payload);
        $this->provenanceJson = self::encode($provenance);
        $this->sha256 = $this->calculateSha256();
        $this->createdBy = $createdBy;
        $this->createdAt = $createdAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getPeriod(): AccountingPeriod
    {
        return $this->period;
    }

    public function getSchemaVersion(): string
    {
        return $this->schemaVersion;
    }

    /** @return array<string, mixed> */
    public function getPayload(): array
    {
        return json_decode($this->payloadJson, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    public function getProvenance(): array
    {
        return json_decode($this->provenanceJson, true, 512, \JSON_THROW_ON_ERROR);
    }

    public function getReviewStatus(): ReviewStatus
    {
        return $this->reviewStatus;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function assertIntegrity(): void
    {
        if (!hash_equals($this->sha256, $this->calculateSha256())) {
            throw new \DomainException('Stored HGA input snapshot no longer matches its content hash.');
        }
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function calculateSha256(): string
    {
        return hash('sha256', self::encode([
            'weg_id' => $this->weg->getId(),
            'period_id' => $this->period->getId(),
            'period_start' => $this->period->getStartDate()->format('Y-m-d'),
            'period_end' => $this->period->getEndDate()->format('Y-m-d'),
            'schema_version' => $this->schemaVersion,
            'payload' => $this->getPayload(),
            'provenance' => $this->getProvenance(),
        ]));
    }

    /** @param array<string, mixed> $values */
    private static function encode(array $values): string
    {
        return json_encode(self::normalize($values), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function normalize(mixed $value): mixed
    {
        if (\is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value, \SORT_STRING);
            }
            foreach ($value as $key => $item) {
                $value[$key] = self::normalize($item);
            }
        } elseif (null !== $value && !\is_scalar($value)) {
            throw new \InvalidArgumentException('Snapshot inputs must contain only JSON scalar values and arrays.');
        }

        return $value;
    }
}
