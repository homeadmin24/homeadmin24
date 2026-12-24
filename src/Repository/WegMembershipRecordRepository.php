<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\User;
use App\Entity\Weg;
use App\Entity\WegMembershipRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WegMembershipRecord> */
class WegMembershipRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WegMembershipRecord::class);
    }

    public function forUserAndWeg(User $user, Weg $weg): ?WegMembershipRecord
    {
        return $this->findOneBy(['user' => $user, 'weg' => $weg]);
    }

    /** @return list<WegMembershipRecord> */
    public function activeForUser(User $user): array
    {
        return $this->findBy(['user' => $user, 'active' => true]);
    }
}
