<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\WegWirtschaftsplanConfig;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<WegWirtschaftsplanConfig> */
final class WegWirtschaftsplanConfigRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WegWirtschaftsplanConfig::class);
    }
}
