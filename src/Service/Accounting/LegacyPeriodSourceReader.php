<?php

declare(strict_types=1);

namespace App\Service\Accounting;

use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Dokument;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\LegacyWegAssignmentRepository;
use App\Service\DocumentStoragePath;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Collects the legacy rows that concern one WEG and period. Read-only; it never derives a missing WEG.
 *
 * @phpstan-type LegacySource array{source_type: 'invoice'|'payment'|'document', source_id: int, source_hash: string, amount: string|null, booking_date: string|null, explicit_weg_id: int|null, related_weg_id: int|null, assigned_year: int|null, simulation: bool, file_available: bool, bank_transaction_id: int|null, bank_transaction_ambiguous: bool}
 */
final readonly class LegacyPeriodSourceReader
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LegacyWegAssignmentRepository $assignments,
        private string $projectDir,
    ) {
    }

    /** @return list<LegacySource> */
    public function invoices(Weg $weg): array
    {
        $ids = $this->assignments->sourceIdsForWegs(LegacyWegSource::Rechnung, [$weg]);
        if ([] === $ids) {
            return [];
        }
        $invoices = $this->entityManager->getRepository(Rechnung::class)->findBy(['id' => $ids]);
        $sources = [];
        foreach ($invoices as $invoice) {
            if (null === $invoice->getId()) {
                continue;
            }
            $date = $invoice->getDatumLeistung();
            $amount = $invoice->getBetragMitSteuern();
            $sourceHash = LegacyBackfillSourceFingerprint::invoice($invoice);
            $sources[] = ['source_type' => 'invoice', 'source_id' => $invoice->getId(), 'source_hash' => $sourceHash, 'amount' => $amount, 'booking_date' => $date?->format('Y-m-d'), 'explicit_weg_id' => $weg->getId(), 'related_weg_id' => null, 'assigned_year' => null, 'simulation' => false, 'file_available' => true, 'bank_transaction_id' => null, 'bank_transaction_ambiguous' => false];
        }

        return $sources;
    }

    /** @return list<LegacySource> */
    public function payments(Weg $weg, AccountingPeriod $period): array
    {
        $year = (int) $period->getStartDate()->format('Y');
        $parameters = ['weg' => $weg, 'sourceType' => LegacyWegSource::Zahlung, 'start' => $period->getStartDate(), 'end' => $period->getEndDate(), 'year' => $year];
        $assigned = $this->entityManager->createQueryBuilder()
            ->select('payment')->from(Zahlung::class, 'payment')
            ->where('payment.id IN (SELECT assignment.sourceId FROM ' . LegacyWegAssignment::class . ' assignment WHERE assignment.sourceType = :sourceType AND assignment.weg = :weg)')
            ->andWhere('(payment.datum BETWEEN :start AND :end OR payment.abrechnungsjahrZuordnung = :year)')
            ->setParameter('weg', $parameters['weg'])->setParameter('sourceType', $parameters['sourceType'])
            ->setParameter('start', $parameters['start'], Types::DATE_IMMUTABLE)->setParameter('end', $parameters['end'], Types::DATE_IMMUTABLE)
            ->setParameter('year', $parameters['year'])->getQuery()->getResult();
        $unassigned = $this->entityManager->createQueryBuilder()
            ->select('payment')->from(Zahlung::class, 'payment')->leftJoin('payment.eigentuemer', 'unit')
            ->where('unit.weg = :weg')
            ->andWhere('payment.id NOT IN (SELECT assignment.sourceId FROM ' . LegacyWegAssignment::class . ' assignment WHERE assignment.sourceType = :sourceType)')
            ->andWhere('(payment.datum BETWEEN :start AND :end OR payment.abrechnungsjahrZuordnung = :year)')
            ->setParameter('weg', $parameters['weg'])->setParameter('sourceType', $parameters['sourceType'])
            ->setParameter('start', $parameters['start'], Types::DATE_IMMUTABLE)->setParameter('end', $parameters['end'], Types::DATE_IMMUTABLE)
            ->setParameter('year', $parameters['year'])->getQuery()->getResult();
        $sources = [];
        foreach (array_merge($assigned, $unassigned) as $payment) {
            if (!$payment instanceof Zahlung || null === $payment->getId()) {
                continue;
            }
            $assignment = $this->assignments->forSource(LegacyWegSource::Zahlung, $payment->getId());
            $date = $payment->getDatum();
            $amount = $payment->getBetrag();
            $ownerWegId = $payment->getEigentuemer()?->getWeg()?->getId();
            $invoiceAssignment = null === $payment->getRechnung()?->getId() ? null : $this->assignments->forSource(LegacyWegSource::Rechnung, $payment->getRechnung()->getId());
            $invoiceWegId = $invoiceAssignment?->getWeg()->getId();
            $linkedTransactions = $this->entityManager->getRepository(BankTransaction::class)->findBy(['legacyPayment' => $payment]);
            $linkedTransactionIds = array_values(array_filter(array_map(static fn (BankTransaction $bankTransaction): ?int => $bankTransaction->getId(), $linkedTransactions)));
            sort($linkedTransactionIds, \SORT_NUMERIC);
            $bankTransactionId = 1 === \count($linkedTransactionIds) ? $linkedTransactionIds[0] : null;
            $bankTransactionAmbiguous = \count($linkedTransactionIds) > 1;
            $relatedWegId = $ownerWegId;
            if (null !== $invoiceWegId && $invoiceWegId !== $weg->getId()) {
                $relatedWegId = $invoiceWegId;
            }
            $sourceHash = LegacyBackfillSourceFingerprint::payment($payment, $ownerWegId, $invoiceWegId, $linkedTransactionIds);
            $sources[] = ['source_type' => 'payment', 'source_id' => $payment->getId(), 'source_hash' => $sourceHash, 'amount' => $amount, 'booking_date' => $date?->format('Y-m-d'), 'explicit_weg_id' => $assignment?->getWeg()->getId(), 'related_weg_id' => $relatedWegId, 'assigned_year' => $payment->getAbrechnungsjahrZuordnung(), 'simulation' => $payment->isSimulation(), 'file_available' => true, 'bank_transaction_id' => $bankTransactionId, 'bank_transaction_ambiguous' => $bankTransactionAmbiguous];
        }

        return $sources;
    }

    /** @return list<LegacySource> */
    public function documents(Weg $weg): array
    {
        $documents = $this->entityManager->getRepository(Dokument::class)->findBy(['weg' => $weg]);
        $invoiceIds = $this->assignments->sourceIdsForWegs(LegacyWegSource::Rechnung, [$weg]);
        if ([] !== $invoiceIds) {
            $invoices = $this->entityManager->getRepository(Rechnung::class)->findBy(['id' => $invoiceIds]);
            foreach ($this->entityManager->getRepository(Dokument::class)->findBy(['rechnung' => $invoices]) as $document) {
                $documents[] = $document;
            }
        }
        $unique = [];
        foreach ($documents as $document) {
            if (null !== $document->getId()) {
                $unique[$document->getId()] = $document;
            }
        }
        $sources = [];
        foreach ($unique as $document) {
            $directWegId = $document->getWeg()?->getId();
            $invoice = $document->getRechnung();
            $invoiceAssignment = null === $invoice?->getId() ? null : $this->assignments->forSource(LegacyWegSource::Rechnung, $invoice->getId());
            $invoiceWegId = $invoiceAssignment?->getWeg()->getId();
            $explicitWegId = $directWegId;
            $relatedWegId = $invoiceWegId;
            $path = null;
            try {
                $path = DocumentStoragePath::existingFile($this->projectDir, $document->getDateipfad());
            } catch (\InvalidArgumentException) {
            }
            $fileAvailable = null !== $path;
            $fileHash = $fileAvailable ? hash_file('sha256', $path) : false;
            $sourceHash = LegacyBackfillSourceFingerprint::document($document, false === $fileHash ? null : $fileHash);
            $sources[] = ['source_type' => 'document', 'source_id' => $document->getId(), 'source_hash' => $sourceHash, 'amount' => null, 'booking_date' => null, 'explicit_weg_id' => $explicitWegId, 'related_weg_id' => $relatedWegId, 'assigned_year' => null, 'simulation' => false, 'file_available' => $fileAvailable, 'bank_transaction_id' => null, 'bank_transaction_ambiguous' => false];
        }

        return $sources;
    }

    /**
     * Legacy rows dated in the period (or undated) that no WEG has been named for. Their WEG is
     * unknown, so they can neither be counted nor ruled out for a single WEG.
     */
    public function unassignedCount(LegacyWegSource $type, AccountingPeriod $period): int
    {
        $payment = LegacyWegSource::Zahlung === $type;
        $date = $payment ? 'source.datum' : 'source.datumLeistung';
        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(source.id)')->from($payment ? Zahlung::class : Rechnung::class, 'source')
            ->where('source.id NOT IN (SELECT assignment.sourceId FROM ' . LegacyWegAssignment::class . ' assignment WHERE assignment.sourceType = :sourceType)')
            ->setParameter('sourceType', $type)
            ->setParameter('start', $period->getStartDate(), Types::DATE_IMMUTABLE)->setParameter('end', $period->getEndDate(), Types::DATE_IMMUTABLE);
        $inPeriod = $date . ' BETWEEN :start AND :end OR ' . $date . ' IS NULL';
        if ($payment) {
            // Payments of a unit are reported by payments() for the WEG of that unit.
            $query->andWhere('source.eigentuemer IS NULL')->andWhere('source.isSimulation = false')
                ->setParameter('year', (int) $period->getStartDate()->format('Y'));
            $inPeriod .= ' OR source.abrechnungsjahrZuordnung = :year';
        }

        return (int) $query->andWhere('(' . $inPeriod . ')')->getQuery()->getSingleScalarResult();
    }
}
