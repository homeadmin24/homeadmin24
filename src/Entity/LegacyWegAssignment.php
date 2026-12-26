<?php

declare(strict_types=1);

namespace App\Entity;

use App\Accounting\Value\LegacyWegSource;
use App\Repository\LegacyWegAssignmentRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: LegacyWegAssignmentRepository::class)]
#[ORM\Table(name: 'legacy_weg_assignment')]
#[ORM\UniqueConstraint(name: 'uniq_legacy_weg_source', columns: ['source_type', 'source_id'])]
#[ORM\Index(name: 'idx_legacy_weg_assignment_weg', columns: ['weg_id', 'source_type'])]
final class LegacyWegAssignment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: LegacyWegSource::class)]
    private LegacyWegSource $sourceType;

    #[ORM\Column]
    private int $sourceId;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    public function __construct(LegacyWegSource $sourceType, int $sourceId, Weg $weg)
    {
        if ($sourceId <= 0) {
            throw new \InvalidArgumentException('Persisted source ID required');
        }
        $this->sourceType = $sourceType;
        $this->sourceId = $sourceId;
        $this->weg = $weg;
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

    public function getWeg(): Weg
    {
        return $this->weg;
    }
}
