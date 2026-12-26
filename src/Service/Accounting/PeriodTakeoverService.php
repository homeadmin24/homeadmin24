<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Exception\PeriodTakeoverConflict;
use App\Accounting\Value\AccountingEntryField;
use App\Accounting\Value\AccountingEntryInvoiceLinkRole;
use App\Accounting\Value\AccountingPeriodStatus;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\EntryKind;
use App\Accounting\Value\EvidenceSourceType;
use App\Accounting\Value\LegacyAccountingTargetRole;
use App\Accounting\Value\LegacyWegSource;
use App\Accounting\Value\Money;
use App\Accounting\Value\ReviewStatus;
use App\Entity\Accounting\AccountingEntry;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\DocumentVersion;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Dokument;
use App\Entity\Zahlung;
use App\Security\WegMembershipAccess;
use App\Service\DocumentStoragePath;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Turns payments and invoices into entries, records evidence and reviews them. Every step is started by a
 * person and works on the current state, so a repeated or outdated request changes nothing twice.
 *
 * @phpstan-import-type TakeoverState from PeriodTakeoverReader
 * @phpstan-import-type EntryRow from PeriodTakeoverReader
 */
final readonly class PeriodTakeoverService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private WegMembershipAccess $wegAccess,
        private PeriodTakeoverReader $reader,
        private AccountingEntryService $entries,
        private LegacySourceMappingService $mappings,
        private AccountingEntryInvoiceLinkService $invoiceLinks,
        private AccountingEntryEvidenceService $evidence,
        private DocumentVersionService $documentVersions,
        private BankExportEvidenceFinder $bankExports,
        private string $projectDir,
    ) {
    }

    /**
     * @param array<int, EntryKind> $payments chosen kind by payment ID
     * @param list<int>             $invoices invoices whose unpaid rest becomes an entry
     */
    public function take(AccountingPeriod $period, array $payments, array $invoices): int
    {
        return $this->locked($period, function () use ($period, $payments, $invoices): int {
            $taken = 0;
            foreach ($this->reader->read($period)['payments'] as $row) {
                $payment = $row['payment'];
                $kind = $payments[(int) $payment->getId()] ?? null;
                if (null === $kind) {
                    continue;
                }
                $this->assertNotInAnotherPeriod($payment);
                $entry = $this->entries->create($period->getWeg(), $period, $kind->amount($payment->getBetrag()), $kind->category(), $kind->type(), $this->date($payment->getDatum()), null, null, $payment->getDienstleister(), 'legacy_zahlung', null, 'Zahlung ' . $payment->getId() . ' übernommen');
                $this->mapPayment($payment, $row['hash'], $entry);
                ++$taken;
            }
            $this->applyLinks($period);
            foreach ($this->reader->read($period)['invoices'] as $row) {
                $invoice = $row['invoice'];
                if (!\in_array($invoice->getId(), $invoices, true)) {
                    continue;
                }
                $kind = EntryKind::Cost;
                $entry = $this->entries->create($period->getWeg(), $period, $row['open'], $kind->category(), $kind->type(), $this->date($invoice->getDatumLeistung()), null, null, $invoice->getDienstleister(), 'legacy_rechnung', null, 'Offener Betrag der Rechnung ' . $invoice->getId() . ' übernommen');
                $this->invoiceLinks->linkInvoice($entry, $invoice, AccountingEntryInvoiceLinkRole::CostSource, PeriodTakeoverReader::REST, $row['open']->minorUnits());
                $this->mapInvoice((int) $invoice->getId(), $row['hash'], $entry);
                ++$taken;
            }

            return $taken;
        });
    }

    /**
     * Brings entries in line with payments that were edited after the takeover, and invoices with their entries.
     *
     * @param list<int> $payments
     */
    public function refresh(AccountingPeriod $period, array $payments): int
    {
        return $this->locked($period, function () use ($period, $payments): int {
            $updated = 0;
            foreach ($this->reader->read($period)['changed'] as $row) {
                $payment = $row['payment'];
                if (!\in_array($payment->getId(), $payments, true)) {
                    continue;
                }
                $entry = $row['entry'];
                $kind = $this->reader->kind($entry) ?? throw new PeriodTakeoverConflict(\sprintf('Die Art der Buchung %d wird hier nicht unterstützt.', $entry->getId()));
                $amount = $kind->amount($payment->getBetrag());
                $date = $this->date($payment->getDatum());
                if ($amount->minorUnits() !== $entry->getAmount()->minorUnits() || $date->format('Y-m-d') !== $entry->getBookingDate()->format('Y-m-d')) {
                    $this->amend($entry, $kind, $amount, $date, 'Zahlung ' . $payment->getId() . ' wurde geändert');
                }
                $this->mapPayment($payment, $row['hash'], $entry);
                ++$updated;
            }

            return $updated + $this->applyLinks($period);
        });
    }

    /** @param list<int> $entryIds */
    public function proveByBankExport(AccountingPeriod $period, array $entryIds): int
    {
        return $this->locked($period, function () use ($period, $entryIds): int {
            $rows = [];
            foreach ($this->selected($period, $entryIds) as $row) {
                if (!$row['complete'] && null !== $row['payment']) {
                    $rows[(int) $row['payment']->getId()] = $row;
                }
            }
            $matches = $this->bankExports->find($period->getWeg(), array_values(array_map(static fn (array $row): Zahlung => $row['payment'], $rows)));
            foreach ($matches as $paymentId => $match) {
                foreach ([[AccountingEntryField::Amount, $match['amount']], [AccountingEntryField::BookingDate, $match['date']]] as [$field, $value]) {
                    $this->evidence->record($rows[$paymentId]['entry'], $field, EvidenceSourceType::CsvImport, null, $match['locator'], $value, 'bank_export_match', '1', null, $match['sha256'], null);
                }
            }

            return \count($matches);
        });
    }

    /**
     * Records that a person compared amount and date with the named source.
     *
     * @param list<int> $entryIds
     */
    public function proveManually(AccountingPeriod $period, array $entryIds, ?Dokument $document, string $locator): int
    {
        $locator = mb_trim($locator);
        if ('' === $locator || mb_strlen($locator) > 500) {
            throw new PeriodTakeoverConflict('Bitte die Fundstelle mit höchstens 500 Zeichen angeben.');
        }
        if (null !== $document && $document->getWeg()?->getId() !== $period->getWeg()->getId()) {
            throw new PeriodTakeoverConflict('Das Dokument gehört nicht zu dieser WEG.');
        }

        return $this->locked($period, function () use ($period, $entryIds, $document, $locator): int {
            $rows = array_filter($this->selected($period, $entryIds), static fn (array $row): bool => !$row['complete']);
            if ([] === $rows) {
                return 0;
            }
            $version = null === $document ? null : $this->documentVersion($document);
            $type = null === $version ? EvidenceSourceType::Manual : EvidenceSourceType::DocumentVersion;
            foreach ($rows as $row) {
                $entry = $row['entry'];
                foreach ([[AccountingEntryField::Amount, $entry->getAmount()->toCanonical()], [AccountingEntryField::BookingDate, $entry->getBookingDate()->format('Y-m-d')]] as [$field, $value]) {
                    $this->evidence->record($entry, $field, $type, $version, $locator, $value, 'manual_comparison', '1', null, $version?->getSha256(), null);
                }
            }

            return \count($rows);
        });
    }

    /**
     * Confirms the selected proposals that are proven and still match their source.
     *
     * @param list<int> $entryIds
     */
    public function confirm(AccountingPeriod $period, array $entryIds): int
    {
        return $this->locked($period, function () use ($period, $entryIds): int {
            $confirmed = 0;
            foreach ($this->selected($period, $entryIds) as $row) {
                if ($row['complete'] && 'current' === $row['state'] && ReviewStatus::Proposed === $row['entry']->getReviewStatus()) {
                    $this->entries->review($row['entry'], ReviewStatus::Confirmed, 'Betrag, Datum und Art geprüft');
                    ++$confirmed;
                }
            }

            return $confirmed;
        });
    }

    public function reject(AccountingPeriod $period, int $entryId, string $reason): void
    {
        $this->locked($period, function () use ($period, $entryId, $reason): int {
            $entry = $this->single($period, $entryId)['entry'];
            if (ReviewStatus::Rejected !== $entry->getReviewStatus()) {
                $this->withdraw($entry, $reason);
            }

            return $this->applyLinks($period);
        });
    }

    /** Submits an entry again, for example with another kind. It then needs a new confirmation. */
    public function propose(AccountingPeriod $period, int $entryId, EntryKind $kind, string $reason): void
    {
        $this->locked($period, function () use ($period, $entryId, $kind, $reason): int {
            $row = $this->single($period, $entryId);
            if (null === $row['payment']) {
                throw new PeriodTakeoverConflict('Nur Buchungen zu einer Zahlung dieser Periode lassen sich ändern.');
            }
            $this->amend($row['entry'], $kind, $kind->amount($row['payment']->getBetrag()), $this->date($row['payment']->getDatum()), $reason);

            return 1;
        });
    }

    private function applyLinks(AccountingPeriod $period): int
    {
        $links = $this->reader->read($period)['links'];
        foreach ($links['withdraw'] as $entry) {
            $this->withdraw($entry, 'Der offene Rechnungsbetrag hat sich geändert');
        }
        foreach ($links['remove'] as $link) {
            $this->entityManager->remove($link);
        }
        // Removed positions must be gone before the same position is written again.
        $this->entityManager->flush();
        foreach ($links['add'] as $row) {
            $this->invoiceLinks->linkInvoice($row['entry'], $row['invoice'], AccountingEntryInvoiceLinkRole::CostSource, $row['key'], $row['amount']);
        }
        foreach ($links['map'] as $row) {
            $this->mapInvoice((int) $row['invoice']->getId(), $row['hash'], $row['entry']);
        }

        return \count($links['withdraw']) + \count($links['remove']) + \count($links['add']) + \count($links['map']);
    }

    private function withdraw(AccountingEntry $entry, string $reason): void
    {
        if (ReviewStatus::Proposed !== $entry->getReviewStatus()) {
            $this->entries->amend($entry, $entry->getAmount(), $entry->getCategory(), $entry->getEntryType(), $entry->getBookingDate(), $entry->getServiceStart(), $entry->getServiceEnd(), $entry->getDienstleister(), $entry->getSourceType(), $entry->getConfidenceBasisPoints(), $reason);
        }
        $this->entries->review($entry, ReviewStatus::Rejected, $reason);
        foreach ($this->entityManager->getRepository(AccountingEntryInvoiceLink::class)->findBy(['entry' => $entry, 'positionKey' => PeriodTakeoverReader::REST]) as $link) {
            $this->entityManager->remove($link);
        }
        $this->entityManager->flush();
    }

    private function amend(AccountingEntry $entry, EntryKind $kind, Money $amount, \DateTimeImmutable $date, string $reason): void
    {
        $this->entries->amend($entry, $amount, $kind->category(), $kind->type(), $date, $entry->getServiceStart(), $entry->getServiceEnd(), $entry->getDienstleister(), $entry->getSourceType(), $entry->getConfidenceBasisPoints(), $reason);
    }

    private function mapPayment(Zahlung $payment, string $hash, AccountingEntry $entry): void
    {
        $this->mappings->map(LegacyWegSource::Zahlung, (int) $payment->getId(), $hash, $entry, LegacyAccountingTargetRole::PaymentOrigin, \sprintf('payment:%d:%s', $payment->getId(), mb_substr($hash, 0, 32)));
    }

    /** An invoice can be proposed again after a rejection, so the entry is part of the key. */
    private function mapInvoice(int $invoiceId, string $hash, AccountingEntry $entry): void
    {
        $this->mappings->map(LegacyWegSource::Rechnung, $invoiceId, $hash, $entry, LegacyAccountingTargetRole::InvoicePosition, \sprintf('invoice:%d:entry:%d', $invoiceId, $entry->getId()));
    }

    /** Moving a payment to another year must not count it twice. */
    private function assertNotInAnotherPeriod(Zahlung $payment): void
    {
        foreach ($this->entityManager->getRepository(LegacySourceMapping::class)->findBy(['sourceType' => LegacyWegSource::Zahlung, 'sourceId' => $payment->getId()]) as $mapping) {
            if (ReviewStatus::Rejected !== $mapping->getEntry()->getReviewStatus()) {
                throw new PeriodTakeoverConflict(\sprintf('Zahlung %d ist schon als Buchung %d in der Periode ab %s enthalten. Bitte dort zuerst zurückweisen.', $payment->getId(), $mapping->getEntry()->getId(), $mapping->getEntry()->getPeriod()->getStartDate()->format('d.m.Y')));
            }
        }
    }

    private function documentVersion(Dokument $document): DocumentVersion
    {
        try {
            $hash = hash_file('sha256', DocumentStoragePath::requireExistingFile($this->projectDir, $document->getDateipfad()));
        } catch (\InvalidArgumentException) {
            throw new PeriodTakeoverConflict('Die Datei zu diesem Dokument fehlt.');
        }
        $latest = $this->entityManager->getRepository(DocumentVersion::class)->findOneBy(['document' => $document], ['version' => 'DESC']);
        $number = match (true) {
            null === $latest => 1,
            $latest->getSha256() === $hash => $latest->getVersion(),
            default => $latest->getVersion() + 1,
        };

        return $this->documentVersions->createVersion($document, $number);
    }

    /**
     * @param list<int> $entryIds
     *
     * @return list<EntryRow>
     */
    private function selected(AccountingPeriod $period, array $entryIds): array
    {
        return array_values(array_filter($this->reader->read($period)['entries'], static fn (array $row): bool => \in_array($row['entry']->getId(), $entryIds, true)));
    }

    /** @return EntryRow */
    private function single(AccountingPeriod $period, int $entryId): array
    {
        return $this->selected($period, [$entryId])[0] ?? throw new PeriodTakeoverConflict('Diese Buchung gehört nicht zu dieser Periode.');
    }

    private function date(?\DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date ?? throw new PeriodTakeoverConflict('Das Datum fehlt.'))->setTime(0, 0);
    }

    /** @param callable(): int $change */
    private function locked(AccountingPeriod $period, callable $change): int
    {
        $this->wegAccess->assertAllowed($period->getWeg(), AccountingPermission::Write);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $this->entityManager->lock($period->getWeg(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($period, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($period);
            if (AccountingPeriodStatus::Closed === $period->getStatus()) {
                throw new PeriodTakeoverConflict('Die Periode ist abgeschlossen und lässt sich nicht mehr ändern.');
            }
            $result = $change();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }
}
