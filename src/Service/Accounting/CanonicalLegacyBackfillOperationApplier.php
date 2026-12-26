<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillApplyResult;
use App\Accounting\Backfill\LegacyBackfillOperationApplier;
use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\EvidenceSourceType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyPaymentAmount;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingEntryRevision;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\LegacyBackfillBatchItem;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Dokument;
use App\Entity\Rechnung;
use App\Entity\User;
use App\Entity\Zahlung;
use App\Repository\Accounting\BankTransactionRepository;
use App\Repository\Accounting\LegacySourceMappingRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Security\WegMembershipAccess;
use App\Service\DocumentStoragePath;
use Doctrine\ORM\EntityManagerInterface;

/** Applies only fully explicit, source-bound operations from a reviewed mapping file. */
final readonly class CanonicalLegacyBackfillOperationApplier implements LegacyBackfillOperationApplier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacyWegAssignmentRepository $assignments,
        private BankTransactionRepository $bankTransactions,
        private LegacySourceMappingRepository $sourceMappings,
        private DocumentVersionService $documentVersions,
        private AccountingEntryEvidenceService $entryEvidence,
        private WegMembershipAccess $wegAccess,
        private string $projectDir,
    ) {
    }

    /** @param array<string, mixed> $approvedOperation */
    public function apply(LegacyBackfillBatchItem $item, array $approvedOperation, User $actor): LegacyBackfillApplyResult
    {
        $batch = $item->getBatch();
        $weg = $batch->getWeg();
        $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        $sourceType = $item->getSourceType();

        if ('invoice' === $sourceType) {
            $invoice = $this->entityManager->find(Rechnung::class, $item->getSourceId());
            if (!$invoice instanceof Rechnung || !$this->explicitlyAssigned(LegacyWegSource::Rechnung, $item->getSourceId(), $weg)) {
                return LegacyBackfillApplyResult::rejected('explicit_invoice_assignment_required');
            }
            if (!hash_equals($item->getSourceSha256(), LegacyBackfillSourceFingerprint::invoice($invoice))) {
                return LegacyBackfillApplyResult::rejected('source_changed');
            }

            return $this->createEntryOperation($item, $approvedOperation, $actor, LegacyWegSource::Rechnung, $invoice, null);
        }

        if ('payment' === $sourceType) {
            $payment = $this->entityManager->find(Zahlung::class, $item->getSourceId());
            if (!$payment instanceof Zahlung || $payment->isSimulation()) {
                return LegacyBackfillApplyResult::rejected($payment instanceof Zahlung ? 'simulation_excluded' : 'source_missing');
            }
            $assignment = $this->assignments->forSource(LegacyWegSource::Zahlung, $item->getSourceId());
            if (null === $assignment || !$this->sameWeg($assignment->getWeg(), $weg)) {
                return LegacyBackfillApplyResult::rejected('explicit_payment_assignment_required');
            }
            $ownerWegId = $payment->getEigentuemer()?->getWeg()?->getId();
            $invoice = $payment->getRechnung();
            $invoiceAssignment = null === $invoice?->getId() ? null : $this->assignments->forSource(LegacyWegSource::Rechnung, $invoice->getId());
            $invoiceWegId = $invoiceAssignment?->getWeg()->getId();
            $transactions = $this->bankTransactions->findBy(['legacyPayment' => $payment]);
            $transactionIds = array_values(array_filter(array_map(static fn (BankTransaction $transaction): ?int => $transaction->getId(), $transactions)));
            sort($transactionIds, \SORT_NUMERIC);
            if ((null !== $ownerWegId && $ownerWegId !== $weg->getId()) || (null !== $invoiceWegId && $invoiceWegId !== $weg->getId())) {
                return LegacyBackfillApplyResult::rejected('related_weg_mismatch');
            }
            if (!hash_equals($item->getSourceSha256(), LegacyBackfillSourceFingerprint::payment($payment, $ownerWegId, $invoiceWegId, $transactionIds))) {
                return LegacyBackfillApplyResult::rejected('source_changed');
            }

            if (isset($approvedOperation['target_entry_id'])) {
                return $this->mapPaymentToExistingEntry($item, $approvedOperation, $actor);
            }

            return $this->createEntryOperation($item, $approvedOperation, $actor, LegacyWegSource::Zahlung, null, $payment);
        }

        if ('document' === $sourceType) {
            return $this->attachDocumentOperation($item, $approvedOperation, $actor);
        }

        return LegacyBackfillApplyResult::rejected('unsupported_source_type');
    }

    /** @param array<string, mixed> $operation */
    private function createEntryOperation(LegacyBackfillBatchItem $item, array $operation, User $actor, LegacyWegSource $legacyType, ?Rechnung $invoice, ?Zahlung $payment): LegacyBackfillApplyResult
    {
        $weg = $item->getBatch()->getWeg();
        $period = $item->getBatch()->getPeriod();
        $entryData = $operation['entry'] ?? null;
        if (!\is_array($entryData)) {
            return LegacyBackfillApplyResult::rejected('approved_entry_mapping_missing');
        }
        $positionKey = null;
        $linkRole = null;
        $allocated = null;
        if ($invoice instanceof Rechnung) {
            $positionKey = $operation['invoice_position_key'] ?? null;
            $linkRole = AccountingEntryInvoiceLinkRole::tryFrom((string) ($operation['invoice_link_role'] ?? ''));
            $allocated = $operation['invoice_allocated_minor_units'] ?? null;
            if (!\is_string($positionKey) || null === $linkRole || (null !== $allocated && !\is_int($allocated)) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,79}$/D', $positionKey)) {
                return LegacyBackfillApplyResult::rejected('approved_invoice_link_mapping_required');
            }
        }
        try {
            $amountMinor = $entryData['amount_minor_units'] ?? null;
            if (!\is_int($amountMinor)) {
                return LegacyBackfillApplyResult::rejected('approved_amount_required');
            }
            $amount = Money::fromMinorUnits($amountMinor);
            $amountBasis = $entryData['amount_basis'] ?? null;
            if ($invoice instanceof Rechnung) {
                if ('invoice_total' !== $amountBasis) {
                    return LegacyBackfillApplyResult::rejected('approved_amount_basis_required');
                }
                $sourceAmount = Money::fromCanonical((string) $invoice->getBetragMitSteuern());
            } else {
                $sourceAmount = match ($amountBasis) {
                    'bank_movement' => LegacyPaymentAmount::bankMovement($payment?->getBetrag()),
                    'cost_from_bank_movement' => LegacyPaymentAmount::costFromBankMovement($payment?->getBetrag()),
                    default => null,
                };
                if (!$sourceAmount instanceof Money) {
                    return LegacyBackfillApplyResult::rejected('approved_amount_basis_required');
                }
            }
            if ($amount->minorUnits() !== $sourceAmount->minorUnits()) {
                return LegacyBackfillApplyResult::rejected('approved_amount_differs_from_source');
            }
            $category = AccountingCategory::tryFrom((string) ($entryData['category'] ?? ''));
            $entryType = AccountingEntryType::tryFrom((string) ($entryData['entry_type'] ?? ''));
            $bookingDate = $this->date($entryData['booking_date'] ?? null);
            if (null === $category || null === $entryType || null === $bookingDate) {
                return LegacyBackfillApplyResult::rejected('approved_entry_mapping_invalid');
            }
            $sourceDate = $invoice instanceof Rechnung ? $invoice->getDatumLeistung() : $payment?->getDatum();
            $sourceDate = null === $sourceDate ? null : \DateTimeImmutable::createFromInterface($sourceDate)->setTime(0, 0);
            if (null === $sourceDate || $bookingDate->format('Y-m-d') !== $sourceDate->format('Y-m-d')) {
                return LegacyBackfillApplyResult::rejected('booking_date_differs_from_source');
            }
            $insidePeriod = $bookingDate >= $period->getStartDate() && $bookingDate <= $period->getEndDate();
            $explicitForeignYear = $payment instanceof Zahlung
                && $payment->getAbrechnungsjahrZuordnung() === (int) $period->getStartDate()->format('Y');
            if (!$insidePeriod && !$explicitForeignYear) {
                return LegacyBackfillApplyResult::rejected('booking_date_outside_period');
            }
            $serviceStart = $this->nullableDate($entryData['service_start'] ?? null);
            $serviceEnd = $this->nullableDate($entryData['service_end'] ?? null);
            $confidence = $entryData['confidence_basis_points'] ?? null;
            if (null !== $confidence && !\is_int($confidence)) {
                return LegacyBackfillApplyResult::rejected('approved_entry_mapping_invalid');
            }
            $entry = new AccountingEntry($weg, $period, $amount, $category, $entryType, $bookingDate, $serviceStart, $serviceEnd, null, 'legacy_' . $legacyType->value, $confidence, new \DateTimeImmutable());
        } catch (\InvalidArgumentException|\DomainException|\TypeError) {
            return LegacyBackfillApplyResult::rejected('approved_entry_mapping_invalid');
        }

        $sourceHash = $item->getSourceSha256();
        $role = $invoice instanceof Rechnung
            ? LegacyAccountingTargetRole::InvoicePosition
            : LegacyAccountingTargetRole::PaymentOrigin;
        $targetKey = $item->getSourceType() . ':' . $item->getSourceId() . ':' . mb_substr($sourceHash, 0, 32);
        $existing = $this->sourceMappings->forIdentity($legacyType, $item->getSourceId(), $sourceHash, $weg, $role, $targetKey);
        if (null !== $existing) {
            $snapshot = $existing->getEntry()->snapshot();
            if ($snapshot['amount_minor_units'] !== $amount->minorUnits() || $snapshot['category'] !== $category->value || $snapshot['entry_type'] !== $entryType->value || $snapshot['booking_date'] !== $bookingDate->format('Y-m-d') || $snapshot['review_status'] !== ReviewStatus::Proposed->value || 1 !== $snapshot['revision']) {
                return LegacyBackfillApplyResult::rejected('existing_target_revision_changed');
            }

            return LegacyBackfillApplyResult::applied('AccountingEntry', (int) $existing->getEntry()->getId());
        }

        $at = new \DateTimeImmutable();
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
        $this->entityManager->persist(new AccountingEntryRevision($entry, $actor, $at, 'Approved legacy backfill operation'));
        if ($invoice instanceof Rechnung) {
            $this->entityManager->persist(new AccountingEntryInvoiceLink($entry, $weg, $invoice, $linkRole, $positionKey, $allocated, $at));
        }
        $this->entityManager->persist(new LegacySourceMapping($legacyType, $item->getSourceId(), $sourceHash, $weg, $entry, $role, $targetKey, $actor, $at));
        $this->entityManager->flush();

        return LegacyBackfillApplyResult::applied('AccountingEntry', (int) $entry->getId());
    }

    /** @param array<string, mixed> $operation */
    private function attachDocumentOperation(LegacyBackfillBatchItem $item, array $operation, User $actor): LegacyBackfillApplyResult
    {
        $document = $this->entityManager->find(Dokument::class, $item->getSourceId());
        if (!$document instanceof Dokument || !$this->sameWeg($document->getWeg(), $item->getBatch()->getWeg())) {
            return LegacyBackfillApplyResult::rejected('explicit_document_weg_required');
        }
        try {
            $path = DocumentStoragePath::requireExistingFile($this->projectDir, $document->getDateipfad());
            $hash = hash_file('sha256', $path);
        } catch (\InvalidArgumentException|\RuntimeException) {
            return LegacyBackfillApplyResult::rejected('missing_file');
        }
        if (false === $hash || !hash_equals($item->getSourceSha256(), LegacyBackfillSourceFingerprint::document($document, $hash))) {
            return LegacyBackfillApplyResult::rejected('source_changed');
        }
        $entryId = $operation['target_entry_id'] ?? null;
        $version = $operation['document_version'] ?? null;
        $expectedRevision = $operation['expected_target_revision'] ?? null;
        $field = \is_string($operation['field'] ?? null) ? \App\Accounting\Value\AccountingEntryField::tryFrom($operation['field']) : null;
        if (!\is_int($entryId) || !\is_int($version) || !\is_int($expectedRevision) || null === $field) {
            return LegacyBackfillApplyResult::rejected('approved_document_mapping_required');
        }
        $entry = $this->entityManager->find(AccountingEntry::class, $entryId);
        if (!$entry instanceof AccountingEntry || !$this->sameWeg($entry->getWeg(), $item->getBatch()->getWeg()) || !$this->samePeriod($entry->getPeriod(), $item->getBatch()->getPeriod())) {
            return LegacyBackfillApplyResult::rejected('approved_document_target_invalid');
        }
        if ($entry->getRevision() !== $expectedRevision) {
            return LegacyBackfillApplyResult::rejected('existing_target_revision_changed');
        }
        $version = $this->documentVersions->createVersion($document, $version);
        $link = $this->entryEvidence->record($entry, $field, EvidenceSourceType::DocumentVersion, $version, null, null, null, null, null, $version->getSha256(), 'Legacy document preserved; no value extraction was reviewed.');

        return LegacyBackfillApplyResult::applied('AccountingEntryEvidence', (int) $link->getId());
    }

    /** @param array<string, mixed> $operation */
    private function mapPaymentToExistingEntry(LegacyBackfillBatchItem $item, array $operation, User $actor): LegacyBackfillApplyResult
    {
        $entryId = $operation['target_entry_id'];
        $expectedRevision = $operation['expected_target_revision'] ?? null;
        if (!\is_int($entryId) || !\is_int($expectedRevision) || $expectedRevision < 1) {
            return LegacyBackfillApplyResult::rejected('approved_payment_target_invalid');
        }
        $entry = $this->entityManager->find(AccountingEntry::class, $entryId);
        if (!$entry instanceof AccountingEntry || !$this->sameWeg($entry->getWeg(), $item->getBatch()->getWeg()) || !$this->samePeriod($entry->getPeriod(), $item->getBatch()->getPeriod())) {
            return LegacyBackfillApplyResult::rejected('approved_payment_target_invalid');
        }
        if ($entry->getRevision() !== $expectedRevision) {
            return LegacyBackfillApplyResult::rejected('existing_target_revision_changed');
        }

        $sourceHash = $item->getSourceSha256();
        $targetKey = 'payment:' . $item->getSourceId() . ':' . mb_substr($sourceHash, 0, 32);
        $existing = $this->sourceMappings->forIdentity(LegacyWegSource::Zahlung, $item->getSourceId(), $sourceHash, $item->getBatch()->getWeg(), LegacyAccountingTargetRole::PaymentOrigin, $targetKey);
        if (null !== $existing) {
            if (!$existing->hasTarget($entry)) {
                return LegacyBackfillApplyResult::rejected('existing_payment_mapping_conflict');
            }

            return LegacyBackfillApplyResult::applied('AccountingEntry', $entryId);
        }
        $this->entityManager->persist(new LegacySourceMapping(LegacyWegSource::Zahlung, $item->getSourceId(), $sourceHash, $item->getBatch()->getWeg(), $entry, LegacyAccountingTargetRole::PaymentOrigin, $targetKey, $actor, new \DateTimeImmutable()));
        $this->entityManager->flush();

        return LegacyBackfillApplyResult::applied('AccountingEntry', $entryId);
    }

    private function explicitlyAssigned(LegacyWegSource $type, int $sourceId, \App\Entity\Weg $weg): bool
    {
        $assignment = $this->assignments->forSource($type, $sourceId);

        return null !== $assignment && $this->sameWeg($assignment->getWeg(), $weg);
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (!\is_string($value) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    private function nullableDate(mixed $value): ?\DateTimeImmutable
    {
        return null === $value ? null : $this->date($value);
    }

    private function sameWeg(\App\Entity\Weg $left, \App\Entity\Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }

    private function samePeriod(\App\Entity\Accounting\AccountingPeriod $left, \App\Entity\Accounting\AccountingPeriod $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
