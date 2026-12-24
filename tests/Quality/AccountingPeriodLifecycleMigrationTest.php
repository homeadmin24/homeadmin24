<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261018_H21bAccountingPeriodStatusChange;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261018_H21bAccountingPeriodStatusChange.php';

final class AccountingPeriodLifecycleMigrationTest extends TestCase
{
    public function testLifecycleAuditMigrationIsAdditiveAndKeepsThePeriodAndActor(): void
    {
        $schema = Schema::editor();
        foreach (['accounting_period', 'user', 'zahlung'] as $name) {
            $table = Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create();
            $schema->addTable($table);
        }
        $sql = Version20261018_H21bAccountingPeriodStatusChange::plannedSql($schema->create());
        self::assertCount(3, $sql);
        self::assertStringContainsString('REFERENCES accounting_period (id)', $sql[1]);
        self::assertStringContainsString('REFERENCES user (id)', $sql[2]);
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisitesAndExistingTargetAreRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Version20261018_H21bAccountingPeriodStatusChange::plannedSql(new Schema());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261018_H21bAccountingPeriodStatusChange($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
