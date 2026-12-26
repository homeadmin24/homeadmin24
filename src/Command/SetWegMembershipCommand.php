<?php

declare(strict_types=1);

namespace App\Command;

use App\Accounting\Value\WegMembershipRole;
use App\Entity\WegMembershipRecord;
use App\Repository\UserRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Repository\WegRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:weg-membership:set', description: 'Explicitly set one user membership in one WEG')]
final class SetWegMembershipCommand extends Command
{
    public function __construct(
        private UserRepository $users,
        private WegRepository $wegs,
        private WegMembershipRecordRepository $memberships,
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('user-id', InputArgument::REQUIRED, 'Existing user ID');
        $this->addArgument('weg-id', InputArgument::REQUIRED, 'Existing WEG ID');
        $this->addArgument('role', InputArgument::REQUIRED, 'viewer, property_manager, accountant or admin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = filter_var($input->getArgument('user-id'), \FILTER_VALIDATE_INT);
        $wegId = filter_var($input->getArgument('weg-id'), \FILTER_VALIDATE_INT);
        $role = WegMembershipRole::tryFrom((string) $input->getArgument('role'));
        if (false === $userId || false === $wegId || $userId <= 0 || $wegId <= 0 || null === $role) {
            $io->error('Positive IDs and one valid membership role are required.');

            return Command::INVALID;
        }
        $user = $this->users->find($userId);
        $weg = $this->wegs->find($wegId);
        if (null === $user || null === $weg || !$user->isActive()) {
            $io->error('Active user and WEG must exist.');

            return Command::INVALID;
        }
        $record = $this->memberships->forUserAndWeg($user, $weg);
        if (null === $record) {
            $record = new WegMembershipRecord($user, $weg, [$role]);
            $this->entityManager->persist($record);
        } else {
            $record->setRoles([$role]);
            $record->setActive(true);
        }
        $this->entityManager->flush();
        $io->success('Membership set for the specified user and WEG.');

        return Command::SUCCESS;
    }
}
