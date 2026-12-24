<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: \App\Repository\Accounting\LegacySourceMappingRepository::class)]
#[ORM\Table(name: 'legacy_source_mapping')]
#[ORM\UniqueConstraint(name: 'UNIQ_LEGACY_SOURCE_TARGET', columns: ['source_type', 'source_id', 'source_version', 'weg_id', 'target_role', 'target_key'])]
#[ORM\Index(name: 'IDX_LEGACY_SOURCE_MAPPING_ENTRY', columns: ['accounting_entry_id'])]
#[ORM\Index(name: 'FK_LEGACY_SOURCE_MAPPING_WEG', columns: ['weg_id'])]
#[ORM\Index(name: 'FK_LEGACY_SOURCE_MAPPING_USER', columns: ['mapped_by_id'])]
class LegacySourceMapping
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'source_type', type: 'string', length: 20, enumType: LegacyWegSource::class)]
    private LegacyWegSource $sourceType;

    #[ORM\Column(name: 'source_id', type: 'integer')]
    private int $sourceId;

    #[ORM\Column(name: 'source_version', type: 'string', length: 128)]
    private string $sourceVersion;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    #[ORM\ManyToOne(targetEntity: AccountingEntry::class)]
    #[ORM\JoinColumn(name: 'accounting_entry_id', nullable: false, onDelete: 'CASCADE')]
    private AccountingEntry $entry;

    #[ORM\Column(name: 'target_role', type: 'string', length: 30, enumType: LegacyAccountingTargetRole::class)]
    private LegacyAccountingTargetRole $targetRole;

    #[ORM\Column(name: 'target_key', type: 'string', length: 80)]
    private string $targetKey;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'mapped_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $mappedBy;

    #[ORM\Column(name: 'mapped_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $mappedAt;

    public function __construct(LegacyWegSource $sourceType, int $sourceId, string $sourceVersion, Weg $weg, AccountingEntry $entry, LegacyAccountingTargetRole $targetRole, string $targetKey, User $mappedBy, \DateTimeImmutable $mappedAt)
    {
        if ($sourceId <= 0 || '' === mb_trim($sourceVersion) || mb_strlen($sourceVersion) > 128) {
            throw new \InvalidArgumentException('A positive legacy source ID and explicit version are required.');
        }
        if (!$this->sameWeg($entry->getWeg(), $weg)) {
            throw new \DomainException('Legacy source mapping and entry must belong to the same WEG.');
        }
        $targetKey = mb_trim($targetKey);
        if ('' === $targetKey || mb_strlen($targetKey) > 80 || 1 !== preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]*$/D', $targetKey)) {
            throw new \InvalidArgumentException('A stable target key of 1 to 80 safe characters is required.');
        }
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->sourceVersion = $sourceVersion;
        $this->weg = $weg;
        $this->entry = $entry;
        $this->targetRole = $targetRole;
        $this->targetKey = $targetKey;
        $this->mappedBy = $mappedBy;
        $this->mappedAt = $mappedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSourceType(): LegacyWegSource
    {
        return $this->sourceType;
    }

    public function getSourceId(): int
    {
        return $this->sourceId;
    }

    public function getSourceVersion(): string
    {
        return $this->sourceVersion;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getEntry(): AccountingEntry
    {
        return $this->entry;
    }

    public function getTargetRole(): LegacyAccountingTargetRole
    {
        return $this->targetRole;
    }

    public function getTargetKey(): string
    {
        return $this->targetKey;
    }

    public function getMappedBy(): User
    {
        return $this->mappedBy;
    }

    public function getMappedAt(): \DateTimeImmutable
    {
        return $this->mappedAt;
    }

    public function hasTarget(AccountingEntry $entry): bool
    {
        return $this->entry === $entry || (null !== $entry->getId() && $this->entry->getId() === $entry->getId());
    }

    public function hasIdentity(LegacyWegSource $sourceType, int $sourceId, string $sourceVersion, Weg $weg, LegacyAccountingTargetRole $targetRole, string $targetKey): bool
    {
        return $this->sourceType === $sourceType
            && $this->sourceId === $sourceId
            && $this->sourceVersion === $sourceVersion
            && ($this->weg === $weg || (null !== $weg->getId() && $this->weg->getId() === $weg->getId()))
            && $this->targetRole === $targetRole
            && $this->targetKey === $targetKey;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
