<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Accounting\Backfill\LegacyBackfillPreviewPlanner;
use App\Command\LegacyBackfillPreviewCommand;
use App\Repository\Accounting\AccountingPeriodRepository;
use App\Repository\LegacyWegAssignmentRepository;
use App\Repository\WegMembershipRecordRepository;
use App\Security\WegMembershipAccess;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Console\Tester\CommandTester;

final class LegacyBackfillPreviewCommandTest extends TestCase
{
    public function testMissingWegAndPeriodAreRequiredBeforeAnyDatabaseLookup(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('find');
        $security = $this->createMock(Security::class);
        $memberships = $this->createMock(WegMembershipRecordRepository::class);
        $command = new LegacyBackfillPreviewCommand(
            $entityManager,
            $this->withoutConstructor(AccountingPeriodRepository::class),
            $this->withoutConstructor(LegacyWegAssignmentRepository::class),
            new WegMembershipAccess($security, $memberships),
            new LegacyBackfillPreviewPlanner(),
            '/tmp/homeadmin24-preview-test',
        );
        $tester = new CommandTester($command);

        self::assertSame(\Symfony\Component\Console\Command\Command::INVALID, $tester->execute([]));
        self::assertStringContainsString('Both --weg and --period', $tester->getDisplay());
    }

    /** @template T of object
     * @param class-string<T> $class
     *
     * @return T
     */
    private function withoutConstructor(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
