<?php

declare(strict_types=1);

namespace App\Entity\Accounting;

use App\Accounting\Value\BankTransactionSource;
use App\Accounting\Value\Money;
use App\Entity\User;
use App\Entity\Zahlung;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'bank_transaction')]
#[ORM\UniqueConstraint(name: 'UNIQ_BANK_TRANSACTION_IMPORT_ROW', columns: ['bank_account_id', 'source_type', 'source_sha256', 'source_row_key'])]
#[ORM\Index(name: 'IDX_BANK_TRANSACTION_ACCOUNT_DATE', columns: ['bank_account_id', 'booking_date'])]
#[ORM\Index(name: 'IDX_BANK_TRANSACTION_LEGACY_PAYMENT', columns: ['legacy_payment_id'])]
#[ORM\Index(name: 'IDX_BANK_TRANSACTION_EVIDENCE', columns: ['evidence_reference_id'])]
#[ORM\Index(name: 'IDX_BANK_TRANSACTION_AUTHOR', columns: ['created_by_id'])]
class BankTransaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: BankAccount::class)]
    #[ORM\JoinColumn(name: 'bank_account_id', nullable: false, onDelete: 'RESTRICT')]
    private BankAccount $bankAccount;

    #[ORM\Column(name: 'source_type', type: 'string', length: 20, enumType: BankTransactionSource::class)]
    private BankTransactionSource $sourceType;

    #[ORM\Column(name: 'source_sha256', type: 'string', length: 64, options: ['fixed' => true])]
    private string $sourceSha256;

    #[ORM\Column(name: 'source_row_key', type: 'string', length: 100)]
    private string $sourceRowKey;

    #[ORM\Column(name: 'amount_minor_units', type: 'bigint')]
    private string $amountMinorUnits;

    #[ORM\Column(type: 'string', length: 3)]
    private string $currency = 'EUR';

    #[ORM\Column(name: 'booking_date', type: 'date_immutable')]
    private \DateTimeImmutable $bookingDate;

    #[ORM\Column(name: 'value_date', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $valueDate;

    #[ORM\Column(name: 'bank_reference', type: 'string', length: 255, nullable: true)]
    private ?string $bankReference;

    #[ORM\Column(name: 'counterparty_name', type: 'string', length: 255, nullable: true)]
    private ?string $counterpartyName;

    #[ORM\Column(name: 'remittance_information', type: 'text', nullable: true)]
    private ?string $remittanceInformation;

    #[ORM\ManyToOne(targetEntity: EvidenceReference::class)]
    #[ORM\JoinColumn(name: 'evidence_reference_id', nullable: true, onDelete: 'RESTRICT')]
    private ?EvidenceReference $evidenceReference;

    #[ORM\ManyToOne(targetEntity: Zahlung::class)]
    #[ORM\JoinColumn(name: 'legacy_payment_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Zahlung $legacyPayment;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    public function __construct(
        BankAccount $bankAccount,
        BankTransactionSource $sourceType,
        string $sourceSha256,
        string $sourceRowKey,
        Money $amount,
        \DateTimeImmutable $bookingDate,
        ?\DateTimeImmutable $valueDate,
        ?string $bankReference,
        ?string $counterpartyName,
        ?string $remittanceInformation,
        ?EvidenceReference $evidenceReference,
        ?Zahlung $legacyPayment,
        \DateTimeImmutable $createdAt,
        User $createdBy,
    ) {
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $sourceSha256)) {
            throw new \InvalidArgumentException('Import source must be identified by a lowercase SHA-256 hash.');
        }
        if ('' === mb_trim($sourceRowKey) || mb_strlen($sourceRowKey) > 100) {
            throw new \InvalidArgumentException('Import row key must contain 1 to 100 characters.');
        }
        if (null !== $evidenceReference && (!$this->sameWeg($bankAccount->getWeg(), $evidenceReference->getWeg()) || $sourceSha256 !== $evidenceReference->getSourceSha256())) {
            throw new \DomainException('Transaction evidence must have the same WEG and source hash.');
        }

        $this->bankAccount = $bankAccount;
        $this->sourceType = $sourceType;
        $this->sourceSha256 = $sourceSha256;
        $this->sourceRowKey = mb_trim($sourceRowKey);
        $this->amountMinorUnits = (string) $amount->minorUnits();
        $this->bookingDate = $bookingDate->setTime(0, 0);
        $this->valueDate = $valueDate?->setTime(0, 0);
        $this->bankReference = $this->normalizeOptionalText($bankReference, 255);
        $this->counterpartyName = $this->normalizeOptionalText($counterpartyName, 255);
        $this->remittanceInformation = $this->normalizeOptionalText($remittanceInformation, 4000);
        $this->evidenceReference = $evidenceReference;
        $this->legacyPayment = $legacyPayment;
        $this->createdAt = $createdAt;
        $this->createdBy = $createdBy;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getBankAccount(): BankAccount
    {
        return $this->bankAccount;
    }

    public function getWeg(): \App\Entity\Weg
    {
        return $this->bankAccount->getWeg();
    }

    public function getSourceType(): BankTransactionSource
    {
        return $this->sourceType;
    }

    public function getSourceSha256(): string
    {
        return $this->sourceSha256;
    }

    public function getSourceRowKey(): string
    {
        return $this->sourceRowKey;
    }

    public function getAmount(): Money
    {
        return Money::fromMinorUnits((int) $this->amountMinorUnits);
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getBookingDate(): \DateTimeImmutable
    {
        return $this->bookingDate;
    }

    public function getValueDate(): ?\DateTimeImmutable
    {
        return $this->valueDate;
    }

    public function getBankReference(): ?string
    {
        return $this->bankReference;
    }

    public function getCounterpartyName(): ?string
    {
        return $this->counterpartyName;
    }

    public function getRemittanceInformation(): ?string
    {
        return $this->remittanceInformation;
    }

    public function getEvidenceReference(): ?EvidenceReference
    {
        return $this->evidenceReference;
    }

    public function getLegacyPayment(): ?Zahlung
    {
        return $this->legacyPayment;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedBy(): User
    {
        return $this->createdBy;
    }

    public function matchesPayload(self $other): bool
    {
        return ($this->bankAccount === $other->bankAccount
                || (null !== $this->bankAccount->getId() && $this->bankAccount->getId() === $other->bankAccount->getId()))
            && $this->sourceType === $other->sourceType
            && $this->sourceSha256 === $other->sourceSha256
            && $this->sourceRowKey === $other->sourceRowKey
            && $this->amountMinorUnits === $other->amountMinorUnits
            && $this->bookingDate->format('Y-m-d') === $other->bookingDate->format('Y-m-d')
            && $this->sameDate($this->valueDate, $other->valueDate)
            && $this->bankReference === $other->bankReference
            && $this->counterpartyName === $other->counterpartyName
            && $this->remittanceInformation === $other->remittanceInformation
            && $this->sameNullableEvidence($this->evidenceReference, $other->evidenceReference)
            && $this->sameNullablePayment($this->legacyPayment, $other->legacyPayment);
    }

    private function normalizeOptionalText(?string $value, int $maxLength): ?string
    {
        if (null === $value) {
            return null;
        }
        $value = mb_trim($value);
        if ('' === $value) {
            return null;
        }
        if (mb_strlen($value) > $maxLength) {
            throw new \InvalidArgumentException('Bank transaction text exceeds its storage limit.');
        }

        return $value;
    }

    private function sameWeg(\App\Entity\Weg $left, \App\Entity\Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function sameNullableEvidence(?EvidenceReference $left, ?EvidenceReference $right): bool
    {
        if (null === $left || null === $right) {
            return null === $left && null === $right;
        }

        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function sameNullablePayment(?Zahlung $left, ?Zahlung $right): bool
    {
        if (null === $left || null === $right) {
            return null === $left && null === $right;
        }

        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function sameDate(?\DateTimeImmutable $left, ?\DateTimeImmutable $right): bool
    {
        if (null === $left || null === $right) {
            return null === $left && null === $right;
        }

        return $left->format('Y-m-d') === $right->format('Y-m-d');
    }
}
