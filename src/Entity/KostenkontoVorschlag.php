<?php

declare(strict_types=1);

namespace App\Entity;

use App\Accounting\Value\ReviewStatus;
use App\Repository\KostenkontoVorschlagRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * AI suggestion for the Kostenkonto of a payment.
 *
 * The suggestion never changes the payment by itself. It lives in its own table
 * so that proposing, confirming and rejecting stay traceable.
 */
#[ORM\Entity(repositoryClass: KostenkontoVorschlagRepository::class)]
#[ORM\Table(name: 'kostenkonto_vorschlag')]
#[ORM\Index(name: 'IDX_KONTO_VORSCHLAG_ZAHLUNG', columns: ['zahlung_id', 'status'])]
#[ORM\Index(name: 'IDX_KONTO_VORSCHLAG_KONTO', columns: ['kostenkonto_id'])]
#[ORM\Index(name: 'IDX_KONTO_VORSCHLAG_USER', columns: ['decided_by_id'])]
class KostenkontoVorschlag
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Zahlung $zahlung;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Kostenkonto $kostenkonto;

    #[ORM\Column(type: Types::DECIMAL, precision: 3, scale: 2)]
    private string $confidence;

    #[ORM\Column(type: Types::TEXT)]
    private string $reasoning;

    #[ORM\Column(length: 20, enumType: ReviewStatus::class)]
    private ReviewStatus $status = ReviewStatus::Proposed;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    public function __construct(Zahlung $zahlung, Kostenkonto $kostenkonto, float $confidence, string $reasoning)
    {
        if (!is_finite($confidence) || $confidence < 0 || $confidence > 1) {
            throw new \InvalidArgumentException('Confidence must be between 0 and 1');
        }
        $this->zahlung = $zahlung;
        $this->kostenkonto = $kostenkonto;
        $this->confidence = number_format($confidence, 2, '.', '');
        $this->reasoning = $reasoning;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getZahlung(): Zahlung
    {
        return $this->zahlung;
    }

    public function getKostenkonto(): Kostenkonto
    {
        return $this->kostenkonto;
    }

    public function getConfidence(): string
    {
        return $this->confidence;
    }

    public function getReasoning(): string
    {
        return $this->reasoning;
    }

    public function getStatus(): ReviewStatus
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getDecidedBy(): ?User
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function confirm(User $user): void
    {
        $this->decide(ReviewStatus::Confirmed, $user);
    }

    public function reject(User $user): void
    {
        $this->decide(ReviewStatus::Rejected, $user);
    }

    private function decide(ReviewStatus $status, User $user): void
    {
        if (ReviewStatus::Proposed !== $this->status) {
            throw new \DomainException('Der Vorschlag wurde bereits entschieden.');
        }
        $this->status = $status;
        $this->decidedBy = $user;
        $this->decidedAt = new \DateTimeImmutable();
    }
}
