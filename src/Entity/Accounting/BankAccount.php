<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Entity\BankkontoTyp;
use App\Entity\User;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'bank_account')]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_ACCOUNT_WEG_IDENTITY', columns: ['weg_id', 'account_identity_hash'])]
#[ORM\Index(name: 'IDX_BANK_ACCOUNT_AUTHOR', columns: ['created_by_id'])]
class BankAccount
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'RESTRICT')]
    private Weg $weg;

    #[ORM\Column(name: 'account_type', type: 'string', length: 20, enumType: BankkontoTyp::class)]
    private BankkontoTyp $accountType;

    /** SHA-256 of the normalized bank account identifier; raw account numbers are never stored. */
    #[ORM\Column(name: 'account_identity_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $accountIdentityHash;

    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $label;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    public function __construct(Weg $weg, BankkontoTyp $accountType, string $accountIdentityHash, ?string $label, \DateTimeImmutable $createdAt, User $createdBy)
    {
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $accountIdentityHash)) {
            throw new \InvalidArgumentException('Bank account identity must be a lowercase SHA-256 hash.');
        }
        if (null !== $label && ('' === mb_trim($label) || mb_strlen($label) > 100)) {
            throw new \InvalidArgumentException('Bank account label must contain 1 to 100 characters.');
        }

        $this->weg = $weg;
        $this->accountType = $accountType;
        $this->accountIdentityHash = $accountIdentityHash;
        $this->label = null === $label ? null : mb_trim($label);
        $this->createdAt = $createdAt;
        $this->createdBy = $createdBy;
    }

    public static function fingerprint(string $accountIdentifier): string
    {
        $normalized = mb_strtoupper((string) preg_replace('/\s+/u', '', mb_trim($accountIdentifier)));
        if ('' === $normalized || mb_strlen($normalized) > 256) {
            throw new \InvalidArgumentException('A bank account identifier of 1 to 256 characters is required.');
        }

        return hash('sha256', $normalized);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getWeg(): Weg
    {
        return $this->weg;
    }

    public function getAccountType(): BankkontoTyp
    {
        return $this->accountType;
    }

    public function getAccountIdentityHash(): string
    {
        return $this->accountIdentityHash;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }
}
