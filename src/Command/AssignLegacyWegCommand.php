<?php

declare(strict_types=1);

namespace App\Command;

use App\Accounting\Value\LegacyWegSource;
use App\Entity\LegacyWegAssignment;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\RechnungRepository;
use App\Repository\WegRepository;
use App\Repository\ZahlungRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:legacy-weg:assign', description: 'Explicitly assign one legacy payment or invoice to one WEG')]
final class AssignLegacyWegCommand extends Command
{
    public function __construct(
        private WegRepository $wegs,
        private ZahlungRepository $zahlungen,
        private RechnungRepository $rechnungen,
        private LegacyWegAssignmentRepository $assignments,
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('source-type', InputArgument::REQUIRED, 'zahlung or rechnung');
        $this->addArgument('source-id', InputArgument::REQUIRED, 'Existing source ID');
        $this->addArgument('weg-id', InputArgument::REQUIRED, 'Existing WEG ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $type = LegacyWegSource::tryFrom((string) $input->getArgument('source-type'));
        $sourceId = filter_var($input->getArgument('source-id'), \FILTER_VALIDATE_INT);
        $wegId = filter_var($input->getArgument('weg-id'), \FILTER_VALIDATE_INT);
        if (null === $type || false === $sourceId || false === $wegId || $sourceId <= 0 || $wegId <= 0) {
            $io->error('Known source type and positive IDs are required.');

            return Command::INVALID;
        }
        $weg = $this->wegs->find($wegId);
        $source = LegacyWegSource::Zahlung === $type ? $this->zahlungen->find($sourceId) : $this->rechnungen->find($sourceId);
        if (null === $weg || null === $source) {
            $io->error('Source and WEG must exist.');

            return Command::INVALID;
        }
        if (LegacyWegSource::Zahlung === $type && null !== $source->getEigentuemer()
            && $source->getEigentuemer()->getWeg()?->getId() !== $wegId) {
            $io->error('Payment unit belongs to another WEG.');

            return Command::FAILURE;
        }
        if (LegacyWegSource::Zahlung === $type && null !== $source->getRechnung()) {
            $invoiceId = $source->getRechnung()->getId();
            $invoiceAssignment = null === $invoiceId ? null : $this->assignments->forSource(LegacyWegSource::Rechnung, $invoiceId);
            if (null === $invoiceAssignment || $invoiceAssignment->getWeg()->getId() !== $wegId) {
                $io->error('Linked invoice must be explicitly assigned to the same WEG.');

                return Command::FAILURE;
            }
        }
        $existing = $this->assignments->forSource($type, $sourceId);
        if (null !== $existing) {
            if ($existing->getWeg()->getId() !== $wegId) {
                $io->error('Source is already assigned to another WEG; review it separately.');

                return Command::FAILURE;
            }
            $io->success('Assignment already exists.');

            return Command::SUCCESS;
        }
        $this->entityManager->persist(new LegacyWegAssignment($type, $sourceId, $weg));
        $this->entityManager->flush();
        $io->success('Explicit legacy WEG assignment recorded.');

        return Command::SUCCESS;
    }
}
