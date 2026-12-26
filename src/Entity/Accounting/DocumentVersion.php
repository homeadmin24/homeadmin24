<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Entity\Dokument;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'document_version')]
#[ORM\UniqueConstraint(name: 'UNIQ_DOCUMENT_VERSION_NUMBER', columns: ['document_id', 'version'])]
#[ORM\UniqueConstraint(name: 'UNIQ_DOCUMENT_VERSION_STORAGE_KEY', columns: ['storage_key'])]
#[ORM\Index(name: 'IDX_DOCUMENT_VERSION_WEG_DOCUMENT', columns: ['weg_id', 'document_id'])]
#[ORM\Index(name: 'IDX_DOCUMENT_VERSION_AUTHOR', columns: ['created_by_id'])]
class DocumentVersion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Dokument::class)]
    #[ORM\JoinColumn(name: 'document_id', nullable: false, onDelete: 'RESTRICT')]
    private Dokument $document;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'RESTRICT')]
    private Weg $weg;

    #[ORM\Column(type: 'integer')]
    private int $version;

    #[ORM\Column(type: 'string', length: 64, options: ['fixed' => true])]
    private string $sha256;

    #[ORM\Column(name: 'storage_key', type: 'string', length: 500)]
    private string $storageKey;

    #[ORM\Column(name: 'mime_type', type: 'string', length: 100)]
    private string $mimeType;

    #[ORM\Column(name: 'file_size', type: 'bigint')]
    private string $fileSize;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    public function __construct(Dokument $document, Weg $weg, int $version, string $sha256, string $storageKey, string $mimeType, int $fileSize, \DateTimeImmutable $createdAt, User $createdBy)
    {
        if ($version < 1 || 1 !== preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
            throw new \InvalidArgumentException('Positive document version and lowercase SHA-256 hash are required.');
        }
        if ($fileSize < 0 || '' === mb_trim($mimeType) || mb_strlen($mimeType) > 100) {
            throw new \InvalidArgumentException('Invalid document MIME type or file size.');
        }
        if (null === $document->getWeg() || !$this->sameWeg($document->getWeg(), $weg)) {
            throw new \DomainException('Document versions require an explicit matching document WEG.');
        }
        if (null === $document->getId()) {
            throw new \InvalidArgumentException('Document versions require a persisted document.');
        }
        if (1 !== preg_match('/^versions\/[1-9][0-9]*\/[1-9][0-9]*-[a-f0-9]{64}\.bin$/D', $storageKey)) {
            throw new \InvalidArgumentException('Invalid immutable document storage key.');
        }
        $this->document = $document;
        $this->weg = $weg;
        $this->version = $version;
        $this->sha256 = $sha256;
        $this->storageKey = $storageKey;
        $this->mimeType = $mimeType;
        $this->fileSize = (string) $fileSize;
        $this->createdAt = $createdAt;
        $this->createdBy = $createdBy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDocument(): Dokument
    {
        return $this->document;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getSha256(): string
    {
        return $this->sha256;
    }

    public function getStorageKey(): string
    {
        return $this->storageKey;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getFileSize(): int
    {
        return (int) $this->fileSize;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
