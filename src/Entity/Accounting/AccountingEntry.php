<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Dienstleister;
use App\Entity\Weg;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'accounting_entry')]
#[ORM\Index(name: 'IDX_ACCOUNTING_ENTRY_WEG_PERIOD_REVIEW', columns: ['weg_id', 'accounting_period_id', 'review_status'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_ENTRY_PERIOD_DATE', columns: ['accounting_period_id', 'booking_date'])]
#[ORM\Index(name: 'IDX_ACCOUNTING_ENTRY_DIENSTLEISTER', columns: ['dienstleister_id'])]
class AccountingEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Weg::class)]
    #[ORM\JoinColumn(name: 'weg_id', nullable: false, onDelete: 'CASCADE')]
    private Weg $weg;

    #[ORM\ManyToOne(targetEntity: AccountingPeriod::class)]
    #[ORM\JoinColumn(name: 'accounting_period_id', nullable: false, onDelete: 'RESTRICT')]
    private AccountingPeriod $period;

    #[ORM\Column(name: 'amount_minor_units', type: 'bigint')]
    private string $amountMinorUnits;

    #[ORM\Column(length: 3)]
    private string $currency = 'EUR';

    #[ORM\Column(type: 'string', length: 30, enumType: AccountingCategory::class)]
    private AccountingCategory $category;

    #[ORM\Column(name: 'entry_type', type: 'string', length: 30, enumType: AccountingEntryType::class)]
    private AccountingEntryType $entryType;

    #[ORM\Column(name: 'booking_date', type: 'date_immutable')]
    private \DateTimeImmutable $bookingDate;

    #[ORM\Column(name: 'service_start', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $serviceStart;

    #[ORM\Column(name: 'service_end', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $serviceEnd;

    #[ORM\ManyToOne(targetEntity: Dienstleister::class)]
    #[ORM\JoinColumn(name: 'dienstleister_id', nullable: true, onDelete: 'SET NULL')]
    private ?Dienstleister $dienstleister;

    #[ORM\Column(name: 'source_type', type: 'string', length: 40)]
    private string $sourceType;

    /** Confidence in basis points (0..10000); null means unknown. */
    #[ORM\Column(name: 'confidence_basis_points', type: 'smallint', nullable: true)]
    private ?int $confidenceBasisPoints;

    #[ORM\Column(name: 'review_status', type: 'string', length: 20, enumType: ReviewStatus::class)]
    private ReviewStatus $reviewStatus = ReviewStatus::Proposed;

    #[ORM\Column(type: 'integer')]
    private int $revision = 1;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Weg $weg,
        AccountingPeriod $period,
        Money $amount,
        AccountingCategory $category,
        AccountingEntryType $entryType,
        \DateTimeImmutable $bookingDate,
        ?\DateTimeImmutable $serviceStart,
        ?\DateTimeImmutable $serviceEnd,
        ?Dienstleister $dienstleister,
        string $sourceType,
        ?int $confidenceBasisPoints,
        \DateTimeImmutable $createdAt,
    ) {
        if (!$this->sameWeg($weg, $period->getWeg())) {
            throw new \DomainException('Accounting entry and period must belong to the same WEG.');
        }
        if (AccountingPeriodStatus::Closed === $period->getStatus()) {
            throw new \DomainException('Entries cannot be created in a closed accounting period.');
        }
        if (null !== $serviceStart && null !== $serviceEnd && $serviceEnd < $serviceStart) {
            throw new \InvalidArgumentException('Service end must not precede service start.');
        }
        if ('' === mb_trim($sourceType) || mb_strlen($sourceType) > 40) {
            throw new \InvalidArgumentException('Source type must contain 1 to 40 characters.');
        }
        if (null !== $confidenceBasisPoints && ($confidenceBasisPoints < 0 || $confidenceBasisPoints > 10000)) {
            throw new \InvalidArgumentException('Confidence must be null or between 0 and 10000 basis points.');
        }

        $this->weg = $weg;
        $this->period = $period;
        $this->amountMinorUnits = (string) $amount->minorUnits();
        $this->category = $category;
        $this->entryType = $entryType;
        $this->bookingDate = $bookingDate->setTime(0, 0);
        $this->serviceStart = $serviceStart?->setTime(0, 0);
        $this->serviceEnd = $serviceEnd?->setTime(0, 0);
        $this->dienstleister = $dienstleister;
        $this->sourceType = $sourceType;
        $this->confidenceBasisPoints = $confidenceBasisPoints;
        $this->createdAt = $createdAt;
        $this->updatedAt = $createdAt;
    }

    public function amend(Money $amount, AccountingCategory $category, AccountingEntryType $entryType, \DateTimeImmutable $bookingDate, ?\DateTimeImmutable $serviceStart, ?\DateTimeImmutable $serviceEnd, ?Dienstleister $dienstleister, string $sourceType, ?int $confidenceBasisPoints, \DateTimeImmutable $at): void
    {
        $this->assertMutable();
        if (null !== $serviceStart && null !== $serviceEnd && $serviceEnd < $serviceStart) {
            throw new \InvalidArgumentException('Service end must not precede service start.');
        }
        if ('' === mb_trim($sourceType) || mb_strlen($sourceType) > 40) {
            throw new \InvalidArgumentException('Source type must contain 1 to 40 characters.');
        }
        if (null !== $confidenceBasisPoints && ($confidenceBasisPoints < 0 || $confidenceBasisPoints > 10000)) {
            throw new \InvalidArgumentException('Confidence must be null or between 0 and 10000 basis points.');
        }
        $this->amountMinorUnits = (string) $amount->minorUnits();
        $this->category = $category;
        $this->entryType = $entryType;
        $this->bookingDate = $bookingDate->setTime(0, 0);
        $this->serviceStart = $serviceStart?->setTime(0, 0);
        $this->serviceEnd = $serviceEnd?->setTime(0, 0);
        $this->dienstleister = $dienstleister;
        $this->sourceType = $sourceType;
        $this->confidenceBasisPoints = $confidenceBasisPoints;
        $this->reviewStatus = ReviewStatus::Proposed;
        ++$this->revision;
        $this->updatedAt = $at;
    }

    public function review(ReviewStatus $status, \DateTimeImmutable $at): void
    {
        $this->assertMutable();
        if (ReviewStatus::Proposed !== $this->reviewStatus) {
            throw new \DomainException('Only proposed entries can be reviewed; amend them to submit a new proposal.');
        }
        if (!\in_array($status, [ReviewStatus::Confirmed, ReviewStatus::Rejected], true)) {
            throw new \InvalidArgumentException('A review must confirm or reject the proposed entry.');
        }
        $this->reviewStatus = $status;
        ++$this->revision;
        $this->updatedAt = $at;
    }

    /** @return array<string, int|string|null> */
    public function snapshot(): array
    {
        return [
            'amount_minor_units' => (int) $this->amountMinorUnits,
            'currency' => $this->currency,
            'category' => $this->category->value,
            'entry_type' => $this->entryType->value,
            'booking_date' => $this->bookingDate->format('Y-m-d'),
            'service_start' => $this->serviceStart?->format('Y-m-d'),
            'service_end' => $this->serviceEnd?->format('Y-m-d'),
            'dienstleister_id' => $this->dienstleister?->getId(),
            'source_type' => $this->sourceType,
            'confidence_basis_points' => $this->confidenceBasisPoints,
            'review_status' => $this->reviewStatus->value,
            'revision' => $this->revision,
        ];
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

    public function getAmount(): Money
    {
        return Money::fromMinorUnits((int) $this->amountMinorUnits);
    }

    public function getCategory(): AccountingCategory
    {
        return $this->category;
    }

    public function getEntryType(): AccountingEntryType
    {
        return $this->entryType;
    }

    public function getBookingDate(): \DateTimeImmutable
    {
        return $this->bookingDate;
    }

    public function getServiceStart(): ?\DateTimeImmutable
    {
        return $this->serviceStart;
    }

    public function getServiceEnd(): ?\DateTimeImmutable
    {
        return $this->serviceEnd;
    }

    public function getDienstleister(): ?Dienstleister
    {
        return $this->dienstleister;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getConfidenceBasisPoints(): ?int
    {
        return $this->confidenceBasisPoints;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getReviewStatus(): ReviewStatus
    {
        return $this->reviewStatus;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    private function assertMutable(): void
    {
        if (AccountingPeriodStatus::Closed === $this->period->getStatus()) {
            throw new \DomainException('Entries in a closed accounting period cannot be changed.');
        }
    }

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
