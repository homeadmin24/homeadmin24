<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Accounting\AccountingPeriod;
use App\Service\Accounting\CanonicalHgaCostReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'accounting:hga:costs', description: 'Read canonical cash-date cost positions for an authenticated WEG member')]
final class CanonicalHgaCostsCommand extends Command
{
    public function __construct(private EntityManagerInterface $entityManager, private CanonicalHgaCostReader $reader)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('weg', null, InputOption::VALUE_REQUIRED);
        $this->addOption('period', null, InputOption::VALUE_REQUIRED);
        $this->addOption('include-proposed', null, InputOption::VALUE_NONE, 'Explicitly include proposed entries in an incomplete draft');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $wegId = filter_var($input->getOption('weg'), \FILTER_VALIDATE_INT);
        $periodId = filter_var($input->getOption('period'), \FILTER_VALIDATE_INT);
        if (false === $wegId || false === $periodId || $wegId <= 0 || $periodId <= 0) {
            return Command::INVALID;
        }
        $period = $this->entityManager->find(AccountingPeriod::class, $periodId);
        if (!$period instanceof AccountingPeriod || $period->getWeg()->getId() !== $wegId) {
            return Command::INVALID;
        }
        $output->writeln(json_encode($this->reader->read($period, (bool) $input->getOption('include-proposed')), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));

        return Command::SUCCESS;
    }
}
