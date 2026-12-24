<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Accounting\Exception\OverlappingAccountingPeriod;
use App\Entity\Accounting\AccountingPeriod;
use App\Entity\Weg;
use App\Repository\Accounting\AccountingPeriodRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

final class AccountingPeriodRepositoryTest extends TestCase
{
    public function testDifferentYearsAndDifferentTenantsCanUseTheSameCalendarRange(): void
    {
        $firstWeg = $this->persistedWeg(11);
        $secondWeg = $this->persistedWeg(12);
        $conditions = [];
        $repository = $this->repository([$firstWeg, $firstWeg, $secondWeg], [null, null, null], $conditions);

        $first = $repository->createNonOverlapping($firstWeg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $second = $repository->createNonOverlapping($firstWeg, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2025-12-31'));
        $otherTenant = $repository->createNonOverlapping($secondWeg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));

        self::assertSame($firstWeg, $first->getWeg());
        self::assertSame('2025', $second->getStartDate()->format('Y'));
        self::assertSame($secondWeg, $otherTenant->getWeg());
        self::assertSame(array_merge(
            ['period.weg = :weg', 'period.startDate <= :endDate', 'period.endDate >= :startDate'],
            ['period.weg = :weg', 'period.startDate <= :endDate', 'period.endDate >= :startDate'],
            ['period.weg = :weg', 'period.startDate <= :endDate', 'period.endDate >= :startDate'],
        ), $conditions);
    }

    public function testIdenticalOrOverlappingRangeIsRejectedAfterTenantLockAndRolledBack(): void
    {
        $weg = $this->persistedWeg(21);
        $existing = new AccountingPeriod($weg, new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2024-12-31'));
        $conditions = [];
        $repository = $this->repository([$weg], [$existing], $conditions);

        try {
            $repository->createNonOverlapping($weg, new \DateTimeImmutable('2024-06-01'), new \DateTimeImmutable('2025-05-31'));
            self::fail('Expected overlapping accounting period to be rejected');
        } catch (OverlappingAccountingPeriod) {
            self::assertSame(['period.weg = :weg', 'period.startDate <= :endDate', 'period.endDate >= :startDate'], $conditions);
        }
    }

    /**
     * @param list<Weg>                   $wegs
     * @param list<AccountingPeriod|null> $overlaps
     * @param list<string>                $conditions
     */
    private function repository(array $wegs, array $overlaps, array &$conditions): AccountingPeriodRepository
    {
        $transactionOpen = false;
        $tenantLocked = false;
        $successCount = \count(array_filter($overlaps, static fn (?AccountingPeriod $period): bool => null === $period));
        $overlapCount = \count($overlaps) - $successCount;
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(\count($overlaps)))
            ->method('beginTransaction')
            ->willReturnCallback(static function () use (&$transactionOpen): void {
                self::assertFalse($transactionOpen);
                $transactionOpen = true;
            });
        $connection->expects(self::exactly($successCount))
            ->method('commit')
            ->willReturnCallback(static function () use (&$transactionOpen): void {
                self::assertTrue($transactionOpen);
                $transactionOpen = false;
            });
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$transactionOpen): bool {
            return $transactionOpen;
        });
        if ($overlapCount > 0) {
            $connection->expects(self::exactly($overlapCount))->method('rollBack')->willReturnCallback(static function () use (&$transactionOpen): void {
                self::assertTrue($transactionOpen);
                $transactionOpen = false;
            });
        }

        $query = $this->createMock(Query::class);
        $query->expects(self::exactly(\count($overlaps)))->method('setLockMode')->with(LockMode::PESSIMISTIC_WRITE)->willReturnSelf();
        $query->method('getOneOrNullResult')->willReturnOnConsecutiveCalls(...$overlaps);
        $builder = $this->createMock(QueryBuilder::class);
        $builder->method('select')->willReturnSelf();
        $builder->method('from')->willReturnSelf();
        $builder->expects(self::exactly(3 * \count($overlaps)))->method('andWhere')->willReturnCallback(static function (string $condition) use (&$conditions, $builder): QueryBuilder {
            $conditions[] = $condition;

            return $builder;
        });
        $builder->method('setParameter')->willReturnSelf();
        $builder->method('setMaxResults')->willReturnSelf();
        $builder->method('getQuery')->willReturn($query);

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $manager->method('getClassMetadata')->with(AccountingPeriod::class)->willReturn(new ClassMetadata(AccountingPeriod::class));
        $manager->method('find')->willReturnCallback(static function (string $class, int $id) use ($wegs, &$transactionOpen): Weg {
            self::assertTrue($transactionOpen);
            self::assertSame(Weg::class, $class);
            foreach ($wegs as $weg) {
                if ($weg->getId() === $id) {
                    return $weg;
                }
            }

            throw new \LogicException('Unexpected WEG lookup');
        });
        $manager->method('lock')->willReturnCallback(static function (Weg $weg, LockMode $mode) use (&$transactionOpen, &$tenantLocked): void {
            self::assertTrue($transactionOpen);
            self::assertSame(LockMode::PESSIMISTIC_WRITE, $mode);
            $tenantLocked = true;
        });
        $manager->method('createQueryBuilder')->willReturnCallback(static function () use (&$tenantLocked, $builder): QueryBuilder {
            self::assertTrue($tenantLocked, 'The WEG row must be locked before checking overlap.');

            return $builder;
        });
        $manager->method('persist');
        $manager->method('flush');

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(AccountingPeriod::class)->willReturn($manager);

        return new AccountingPeriodRepository($registry);
    }

    private function persistedWeg(int $id): Weg
    {
        $weg = new Weg();
        (new \ReflectionProperty(Weg::class, 'id'))->setValue($weg, $id);

        return $weg;
    }
}
