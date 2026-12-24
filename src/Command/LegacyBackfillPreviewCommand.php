<?php

declare(strict_types=1);

namespace App\Command;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Accounting\Backfill\LegacyBackfillSourceFingerprint;
use App\Accounting\Comparison\LegacyCanonicalBankMovementComparator;
use App\Accounting\Comparison\LegacyCanonicalInvoiceAmountComparator;
use App\Accounting\Comparison\LegacyCanonicalSourceComparator;
use App\Accounting\Value\AccountingPermission;
use App\Accounting\Value\LegacyWegSource;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Dokument;
use App\Entity\LegacyWegAssignment;
use App\Entity\Rechnung;
use App\Entity\Weg;
use App\Entity\Zahlung;
use App\Repository\Accounting\AccountingPeriodRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Security\WegMembershipAccess;
use App\Service\DocumentStoragePath;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[AsCommand(name: 'accounting:backfill:preview', description: 'Build a read-only, WEG- and period-scoped legacy accounting backfill preview')]
final class LegacyBackfillPreviewCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountingPeriodRepository $periods,
        private readonly LegacyWegAssignmentRepository $assignments,
        private readonly WegMembershipAccess $wegAccess,
        private readonly LegacyBackfillPreviewPlanner $planner,
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('weg', null, InputOption::VALUE_REQUIRED, 'Persisted WEG ID')
            ->addOption('period', null, InputOption::VALUE_REQUIRED, 'Persisted accounting period ID')
            ->addOption('compare', null, InputOption::VALUE_NONE, 'Include read-only canonical source comparison');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $wegId = filter_var($input->getOption('weg'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $periodId = filter_var($input->getOption('period'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!\is_int($wegId) || !\is_int($periodId)) {
            $output->writeln('<error>Both --weg and --period must be positive persisted IDs.</error>');

            return Command::INVALID;
        }

        $weg = $this->entityManager->find(Weg::class, $wegId);
        $period = $this->periods->find($periodId);
        if (!$weg instanceof Weg || !$period instanceof AccountingPeriod || !$this->sameWeg($weg, $period->getWeg())) {
            $output->writeln('<error>The requested WEG and accounting period do not match.</error>');

            return Command::INVALID;
        }
        try {
            $this->wegAccess->assertAllowed($weg, AccountingPermission::Write);
        } catch (AccessDeniedException) {
            $output->writeln('<error>Write membership for the requested WEG is required.</error>');

            return Command::FAILURE;
        }

        $mappingPath = $this->projectDir . '/resources/accounting/legacy-mapping-v1.json';
        $mappingBytes = file_get_contents($mappingPath);
        if (false === $mappingBytes || false === json_decode($mappingBytes, true)) {
            $output->writeln('<error>The versioned mapping card is unavailable or invalid.</error>');

            return Command::FAILURE;
        }
        $mappingVersion = hash('sha256', $mappingBytes);
        $sources = [...$this->invoiceSources($weg), ...$this->paymentSources($weg, $period), ...$this->documentSources($weg)];
        $plan = $this->planner->build($weg, $period, $mappingVersion, $sources);
        if ($input->getOption('compare')) {
            $mappings = $this->entityManager->getRepository(LegacySourceMapping::class)->findBy(['weg' => $weg]);
            $plan['source_comparison'] = (new LegacyCanonicalSourceComparator())->compare($period, $plan, $mappings);
            $links = $this->entityManager->getRepository(AccountingEntryInvoiceLink::class)->findBy(['weg' => $weg]);
            $plan['invoice_amount_comparison'] = (new LegacyCanonicalInvoiceAmountComparator())->compare($period, $plan, $links);
            $transactionIds = array_values(array_unique(array_filter(array_map(static fn (array $row): ?int => 'accepted' === $row['decision'] && 'payment' === $row['source_type'] ? $row['settlement_candidate_id'] : null, $plan['rows']))));
            $transactions = [] === $transactionIds ? [] : $this->entityManager->getRepository(BankTransaction::class)->findBy(['id' => $transactionIds]);
            $allocations = [] === $transactions ? [] : $this->entityManager->getRepository(AccountingEntryPaymentAllocation::class)->findBy(['bankTransaction' => $transactions]);
            $plan['bank_movement_comparison'] = (new LegacyCanonicalBankMovementComparator())->compare($period, $plan, $transactions, $allocations);
        }
        $output->writeln(json_encode($plan, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }

    /** @return list<array{source_type: 'invoice'|'payment'|'document', source_id: int, source_hash: string, amount: string|null, booking_date: string|null, explicit_weg_id: int|null, related_weg_id: int|null, assigned_year: int|null, simulation: bool, file_available: bool, bank_transaction_id: int|null, bank_transaction_ambiguous: bool}> */
    private function invoiceSources(Weg $weg): array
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

    /** @return list<array{source_type: 'invoice'|'payment'|'document', source_id: int, source_hash: string, amount: string|null, booking_date: string|null, explicit_weg_id: int|null, related_weg_id: int|null, assigned_year: int|null, simulation: bool, file_available: bool, bank_transaction_id: int|null, bank_transaction_ambiguous: bool}> */
    private function paymentSources(Weg $weg, AccountingPeriod $period): array
    {
        $year = (int) $period->getStartDate()->format('Y');
        $parameters = ['weg' => $weg, 'sourceType' => LegacyWegSource::Zahlung, 'start' => $period->getStartDate(), 'end' => $period->getEndDate(), 'year' => $year];
        $assigned = $this->entityManager->createQueryBuilder()
            ->select('payment')->from(Zahlung::class, 'payment')
            ->where('payment.id IN (SELECT assignment.sourceId FROM ' . LegacyWegAssignment::class . ' assignment WHERE assignment.sourceType = :sourceType AND assignment.weg = :weg)')
            ->andWhere('(payment.datum BETWEEN :start AND :end OR payment.abrechnungsjahrZuordnung = :year)')
            ->setParameter('weg', $parameters['weg'])->setParameter('sourceType', $parameters['sourceType'])
            ->setParameter('start', $parameters['start'])->setParameter('end', $parameters['end'])
            ->setParameter('year', $parameters['year'])->getQuery()->getResult();
        $unassigned = $this->entityManager->createQueryBuilder()
            ->select('payment')->from(Zahlung::class, 'payment')->leftJoin('payment.eigentuemer', 'unit')
            ->where('unit.weg = :weg')
            ->andWhere('payment.id NOT IN (SELECT assignment.sourceId FROM ' . LegacyWegAssignment::class . ' assignment WHERE assignment.sourceType = :sourceType)')
            ->andWhere('(payment.datum BETWEEN :start AND :end OR payment.abrechnungsjahrZuordnung = :year)')
            ->setParameter('weg', $parameters['weg'])->setParameter('sourceType', $parameters['sourceType'])
            ->setParameter('start', $parameters['start'])->setParameter('end', $parameters['end'])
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

    /** @return list<array{source_type: 'invoice'|'payment'|'document', source_id: int, source_hash: string, amount: string|null, booking_date: string|null, explicit_weg_id: int|null, related_weg_id: int|null, assigned_year: int|null, simulation: bool, file_available: bool, bank_transaction_id: int|null, bank_transaction_ambiguous: bool}> */
    private function documentSources(Weg $weg): array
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

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
