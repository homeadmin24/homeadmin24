<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Container\ContainerInterface;

/** Provides service repositories to Doctrine's ContainerRepositoryFactory without booting the kernel. */
final readonly class RepositoryContainer implements ContainerInterface
{
    public function __construct(private ManagerRegistry $registry)
    {
    }

    public function has(string $id): bool
    {
        return is_subclass_of($id, ServiceEntityRepository::class);
    }

    public function get(string $id): object
    {
        if (!is_subclass_of($id, ServiceEntityRepository::class)) {
            throw new \LogicException('Only service repositories are available.');
        }

        return (new \ReflectionClass($id))->newInstance($this->registry);
    }
}
