<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Value\AccountingCategory;
use App\Accounting\Value\AccountingEntryType;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingHgaInputSnapshot;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\LegacyWegAssignment;
use App\Entity\User;
use App\Entity\Zahlung;
use App\Security\WegMembershipAccess;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Capture provenance without asserting that the source values have been reviewed. */
final readonly class AccountingHgaInputSnapshotService
{
    public function __construct(private EntityManagerInterface $entityManager, private Security $security, private WegMembershipAccess $wegAccess)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $provenance
     */
    public function capture(AccountingPeriod $period, array $payload, array $provenance, string $schemaVersion = 'hga-input-v1'): AccountingHgaInputSnapshot
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || null === $actor->getId()) {
            throw new AccessDeniedException('A persisted capturing user is required.');
        }
        $this->wegAccess->assertAllowed($period->getWeg(), AccountingPermission::Write);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($period, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($period);
            if ('hga-input-v1' === $schemaVersion) {
                $this->assertCanonicalPaymentSources($period, $payload);
            }
            $snapshot = new AccountingHgaInputSnapshot($period, $schemaVersion, $payload, $provenance, $actor, new \DateTimeImmutable());
            $existing = $this->entityManager->getRepository(AccountingHgaInputSnapshot::class)->findOneBy(['period' => $period, 'sha256' => $snapshot->getSha256()]);
            if ($existing instanceof AccountingHgaInputSnapshot) {
                $existing->assertIntegrity();
                $connection->commit();

                return $existing;
            }
            $this->entityManager->persist($snapshot);
            $this->entityManager->flush();
            $connection->commit();

            return $snapshot;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $error;
        }
    }

    /** @param array<string, mixed> $payload */
    private function assertCanonicalPaymentSources(AccountingPeriod $period, array $payload): void
    {
        if (($payload['weg_id'] ?? null) !== $period->getWeg()->getId()
            || ($payload['year'] ?? null) !== (int) $period->getStartDate()->format('Y')
            || !isset($payload['accounting_payments']) || !\is_array($payload['accounting_payments'])) {
            throw new \DomainException('HGA inputs require a matching WEG, year and canonical payment list.');
        }
        $seenEntries = [];
        $seenSources = [];
        foreach ($payload['accounting_payments'] as $payment) {
            $metadata = $payment['metadata'] ?? null;
            $entryId = $payment['entry_id'] ?? null;
            $sourceId = \is_array($metadata) ? ($metadata['id'] ?? null) : null;
            if (!\is_array($metadata) || !\is_int($entryId) || $entryId <= 0 || !\is_int($sourceId) || $sourceId <= 0
                || isset($seenEntries[$entryId]) || isset($seenSources[$sourceId])) {
                throw new \DomainException('Every HGA payment requires unique, persisted source and entry identities.');
            }
            $seenEntries[$entryId] = true;
            $seenSources[$sourceId] = true;
            $entry = $this->entityManager->find(AccountingEntry::class, $entryId);
            $source = $this->entityManager->find(Zahlung::class, $sourceId);
            if (!$entry instanceof AccountingEntry || !$source instanceof Zahlung) {
                throw new \DomainException('Referenced HGA entry or payment does not exist.');
            }
            $this->entityManager->lock($entry, LockMode::PESSIMISTIC_READ);
            $this->entityManager->refresh($entry);
            $this->entityManager->lock($source, LockMode::PESSIMISTIC_READ);
            $this->entityManager->refresh($source);
            $weg = $period->getWeg();
            if ($entry->getWeg()->getId() !== $weg->getId() || $entry->getPeriod()->getWeg()->getId() !== $weg->getId()
                || 'legacy_zahlung' !== $entry->getSourceType() || $source->isSimulation()) {
                throw new \DomainException('HGA entries must originate from a real payment in the same WEG.');
            }
            if (($payment['entry_revision'] ?? null) !== $entry->getRevision()
                || ($payment['amount_minor_units'] ?? null) !== $entry->getAmount()->minorUnits()
                || ($payment['review_status'] ?? null) !== $entry->getReviewStatus()->value
                || !\in_array($entry->getReviewStatus(), [ReviewStatus::Proposed, ReviewStatus::Confirmed], true)) {
                throw new \DomainException('HGA entry amount, revision or review status differs from its canonical source.');
            }
            $assignment = $this->entityManager->getRepository(LegacyWegAssignment::class)->findOneBy(['sourceType' => LegacyWegSource::Zahlung, 'sourceId' => $sourceId, 'weg' => $weg]);
            if (!$assignment instanceof LegacyWegAssignment) {
                throw new \DomainException('Explicit WEG assignment is required for every HGA payment.');
            }
            $ownerWegId = $source->getEigentuemer()?->getWeg()?->getId();
            $invoiceId = $source->getRechnung()?->getId();
            $invoiceAssignment = null === $invoiceId ? null : $this->entityManager->getRepository(LegacyWegAssignment::class)->findOneBy(['sourceType' => LegacyWegSource::Rechnung, 'sourceId' => $invoiceId]);
            $invoiceWegId = $invoiceAssignment?->getWeg()->getId();
            if ((null !== $ownerWegId && $ownerWegId !== $weg->getId()) || (null !== $invoiceId && $invoiceWegId !== $weg->getId())) {
                throw new \DomainException('Related unit or invoice belongs to another or unassigned WEG.');
            }
            $transactionIds = array_map(static fn (BankTransaction $transaction): int => (int) $transaction->getId(), $this->entityManager->getRepository(BankTransaction::class)->findBy(['legacyPayment' => $source]));
            $hash = LegacyBackfillSourceFingerprint::payment($source, $ownerWegId, $invoiceWegId, $transactionIds);
            $mapping = $this->entityManager->getRepository(LegacySourceMapping::class)->findOneBy(['sourceType' => LegacyWegSource::Zahlung, 'sourceId' => $sourceId, 'sourceVersion' => $hash, 'weg' => $weg, 'entry' => $entry, 'targetRole' => LegacyAccountingTargetRole::PaymentOrigin]);
            if (!$mapping instanceof LegacySourceMapping || ($payment['source_sha256'] ?? null) !== $hash) {
                throw new \DomainException('Current payment fingerprint and canonical source mapping are required.');
            }
            $actualMetadata = $this->entityManager->getConnection()->fetchAssociative('SELECT * FROM zahlung WHERE id = ?', [$sourceId]);
            if (!\is_array($actualMetadata)) {
                throw new \DomainException('HGA payment metadata is unavailable.');
            }
            unset($actualMetadata['betrag']);
            ksort($actualMetadata);
            ksort($metadata);
            if ($actualMetadata !== $metadata) {
                throw new \DomainException('HGA payment metadata differs from its persisted source.');
            }
            $bookingDate = $entry->getBookingDate();
            $entryPeriod = $entry->getPeriod();
            $outsidePeriod = $bookingDate < $entryPeriod->getStartDate() || $bookingDate > $entryPeriod->getEndDate();
            if ($source->getDatum()?->format('Y-m-d') !== $bookingDate->format('Y-m-d')
                || ($outsidePeriod && $source->getAbrechnungsjahrZuordnung() !== (int) $entryPeriod->getStartDate()->format('Y'))) {
                throw new \DomainException('HGA entry booking date must match its source and explicit accounting period.');
            }
            $basis = match (true) {
                AccountingEntryType::Expense === $entry->getEntryType() && AccountingCategory::OperatingCost === $entry->getCategory() => 'cost_from_bank_movement',
                AccountingEntryType::Income === $entry->getEntryType() && AccountingCategory::Income === $entry->getCategory(),
                AccountingEntryType::ReserveMovement === $entry->getEntryType() && AccountingCategory::Reserve === $entry->getCategory(),
                AccountingEntryType::Transfer === $entry->getEntryType() && AccountingCategory::Transfer === $entry->getCategory() => 'bank_movement',
                default => throw new \DomainException('Canonical entry category does not define an HGA payment sign basis.'),
            };
            if (($payment['amount_basis'] ?? null) !== $basis) {
                throw new \DomainException('HGA payment sign basis differs from its canonical entry contract.');
            }
        }
    }
}
