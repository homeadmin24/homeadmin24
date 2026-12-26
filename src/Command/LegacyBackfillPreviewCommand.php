<?php

declare(strict_types=1);

namespace App\Command;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Accounting\Comparison\LegacyCanonicalBankMovementComparator;
use App\Accounting\Comparison\LegacyCanonicalInvoiceAmountComparator;
use App\Accounting\Comparison\LegacyCanonicalSourceComparator;
use App\Accounting\Value\AccountingPermission;
use App\Entity\Accounting\AccountingEntryInvoiceLink;
use App\Entity\Accounting\AccountingEntryPaymentAllocation;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Accounting\BankTransaction;
use App\Entity\Accounting\LegacySourceMapping;
use App\Entity\Weg;
use App\Repository\Accounting\AccountingPeriodRepository;
use App\Security\WegMembershipAccess;
use App\Service\Accounting\LegacyPeriodSourceReader;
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
        private readonly LegacyPeriodSourceReader $sources,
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
        $sources = [...$this->sources->invoices($weg), ...$this->sources->payments($weg, $period), ...$this->sources->documents($weg)];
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

    private function sameWeg(Weg $left, Weg $right): bool
    {
        return $left === $right || (null !== $left->getId() && $left->getId() === $right->getId());
    }
}
