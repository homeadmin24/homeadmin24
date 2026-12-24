<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Entity\User;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounting_entry_revision')]
#[ORM\UniqueConstraint(name: 'UNIQ_ACCOUNTING_ENTRY_REVISION_NUMBER', columns: ['accounting_entry_id', 'revision'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_ENTRY_REVISION_AUTHOR', columns: ['author_id'])]
class AccountingEntryRevision
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: AccountingEntry::class)]
    #[ORM\JoinColumn(name: 'accounting_entry_id', nullable: false, onDelete: 'CASCADE')]
    private AccountingEntry $entry;

    #[ORM\Column(type: 'integer')]
    private int $revision;

    /** @var array<string, int|string|null> */
    #[ORM\Column(type: 'json')]
    private array $snapshot;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'author_id', nullable: false, onDelete: 'RESTRICT')]
    private User $author;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', length: 1000)]
    private string $reason;

    public function __construct(AccountingEntry $entry, User $author, \DateTimeImmutable $createdAt, string $reason)
    {
        $reason = mb_trim($reason);
        if ('' === $reason || mb_strlen($reason) > 1000) {
            throw new \InvalidArgumentException('Revision reason must contain 1 to 1000 characters.');
        }
        $this->entry = $entry;
        $this->revision = $entry->getRevision();
        $this->snapshot = $entry->snapshot();
        $this->author = $author;
        $this->createdAt = $createdAt;
        $this->reason = $reason;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEntry(): AccountingEntry
    {
        return $this->entry;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    /** @return array<string, int|string|null> */
    public function getSnapshot(): array
    {
        return $this->snapshot;
    }

    public function getAuthor(): User
    {
        return $this->author;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getReason(): string
    {
        return $this->reason;
    }
}
