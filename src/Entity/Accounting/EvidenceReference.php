<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\EvidenceSourceType;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'evidence_reference')]
#[ORM\Index(name: 'IDX_EVIDENCE_REFERENCE_WEG_SOURCE', columns: ['weg_id', 'source_type'])]
#[ORM\Index(name: 'IDX_EVIDENCE_REFERENCE_DOCUMENT', columns: ['document_version_id'])]
#[ORM\Index(name: 'IDX_EVIDENCE_REFERENCE_AUTHOR', columns: ['created_by_id'])]
class EvidenceReference
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'RESTRICT')]
    private Weg $weg;

    #[ORM\Column(name: 'source_type', type: 'string', length: 30, enumType: EvidenceSourceType::class)]
    private EvidenceSourceType $sourceType;

    #[ORM\ManyToOne(targetEntity: DocumentVersion::class)]
    #[ORM\JoinColumn(name: 'document_version_id', nullable: true, onDelete: 'RESTRICT')]
    private ?DocumentVersion $documentVersion;

    #[ORM\Column(type: 'string', length: 500, nullable: true)]
    private ?string $locator;

    #[ORM\Column(name: 'extracted_value', type: 'text', nullable: true)]
    private ?string $extractedValue;

    #[ORM\Column(name: 'extraction_method', type: 'string', length: 80, nullable: true)]
    private ?string $extractionMethod;

    #[ORM\Column(name: 'method_version', type: 'string', length: 80, nullable: true)]
    private ?string $methodVersion;

    /** Confidence in basis points (0..10000); null means unknown. */
    #[ORM\Column(name: 'confidence_basis_points', type: 'smallint', nullable: true)]
    private ?int $confidenceBasisPoints;

    #[ORM\Column(name: 'source_sha256', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
    private ?string $sourceSha256;

    #[ORM\Column(name: 'absence_reason', type: 'string', length: 500, nullable: true)]
    private ?string $absenceReason;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Weg $weg,
        EvidenceSourceType $sourceType,
        ?DocumentVersion $documentVersion,
        ?string $locator,
        ?string $extractedValue,
        ?string $extractionMethod,
        ?string $methodVersion,
        ?int $confidenceBasisPoints,
        ?string $sourceSha256,
        ?string $absenceReason,
        User $createdBy,
        \DateTimeImmutable $createdAt,
    ) {
        if (null !== $documentVersion && !$this->sameWeg($weg, $documentVersion->getWeg())) {
            throw new \DomainException('Evidence and document version must belong to the same WEG.');
        }
        if ((EvidenceSourceType::DocumentVersion === $sourceType) !== (null !== $documentVersion)) {
            throw new \InvalidArgumentException('Only document-version evidence must reference a document version.');
        }
        if (EvidenceSourceType::CsvImport === $sourceType && (null === $locator || null === $sourceSha256)) {
            throw new \InvalidArgumentException('CSV evidence requires a row locator and source hash.');
        }
        if (EvidenceSourceType::DocumentVersion === $sourceType && (null === $sourceSha256 || $sourceSha256 !== $documentVersion?->getSha256())) {
            throw new \DomainException('Evidence source hash must match the immutable document version.');
        }
        if (null !== $locator && ('' === mb_trim($locator) || mb_strlen($locator) > 500)) {
            throw new \InvalidArgumentException('Evidence locator must contain 1 to 500 characters.');
        }
        if (null !== $extractedValue && '' === mb_trim($extractedValue)) {
            throw new \InvalidArgumentException('Extracted values must not be empty; record absence with a reason.');
        }
        if ((null === $extractedValue) !== (null !== $absenceReason)) {
            throw new \InvalidArgumentException('A missing extracted value requires an absence reason, and a present value must not have one.');
        }
        if (null !== $absenceReason && ('' === mb_trim($absenceReason) || mb_strlen($absenceReason) > 500)) {
            throw new \InvalidArgumentException('Absence reason must contain 1 to 500 characters.');
        }
        foreach ([$extractionMethod, $methodVersion] as $methodPart) {
            if (null !== $methodPart && ('' === mb_trim($methodPart) || mb_strlen($methodPart) > 80)) {
                throw new \InvalidArgumentException('Extraction method metadata must contain 1 to 80 characters.');
            }
        }
        if (null !== $confidenceBasisPoints && ($confidenceBasisPoints < 0 || $confidenceBasisPoints > 10000)) {
            throw new \InvalidArgumentException('Confidence must be null or between 0 and 10000 basis points.');
        }
        if (null !== $sourceSha256 && 1 !== preg_match('/^[a-f0-9]{64}$/D', $sourceSha256)) {
            throw new \InvalidArgumentException('Source hash must be a lowercase SHA-256 hash.');
        }

        $this->weg = $weg;
        $this->sourceType = $sourceType;
        $this->documentVersion = $documentVersion;
        $this->locator = $locator;
        $this->extractedValue = $extractedValue;
        $this->extractionMethod = $extractionMethod;
        $this->methodVersion = $methodVersion;
        $this->confidenceBasisPoints = $confidenceBasisPoints;
        $this->sourceSha256 = $sourceSha256;
        $this->absenceReason = $absenceReason;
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

    public function getSourceType(): EvidenceSourceType
    {
        return $this->sourceType;
    }

    public function getDocumentVersion(): ?DocumentVersion
    {
        return $this->documentVersion;
    }

    public function getLocator(): ?string
    {
        return $this->locator;
    }

    public function getExtractedValue(): ?string
    {
        return $this->extractedValue;
    }

    public function getExtractionMethod(): ?string
    {
        return $this->extractionMethod;
    }

    public function getMethodVersion(): ?string
    {
        return $this->methodVersion;
    }

    public function getConfidenceBasisPoints(): ?int
    {
        return $this->confidenceBasisPoints;
    }

    public function getSourceSha256(): ?string
    {
        return $this->sourceSha256;
    }

    public function getAbsenceReason(): ?string
    {
        return $this->absenceReason;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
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
