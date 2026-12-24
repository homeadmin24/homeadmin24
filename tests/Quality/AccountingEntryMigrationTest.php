<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261019_H22aAccountingEntry;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261019_H22aAccountingEntry.php';

final class AccountingEntryMigrationTest extends TestCase
{
    public function testFreshAndLegacySchemasGetOnlyAdditiveEntryTables(): void
    {
        $schema = Schema::editor();
        foreach (['weg', 'accounting_period', 'user', 'dienstleister', 'zahlung'] as $name) {
            $table = Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create();
            $schema->addTable($table);
        }
        $snapshot = $schema->create();
        $sql = Version20261019_H22aAccountingEntry::plannedSql($snapshot);

        self::assertCount(7, $sql);
        self::assertTrue($snapshot->hasTable('zahlung'));
        self::assertFalse($snapshot->hasTable('accounting_entry'));
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisitesAndUnexpectedTargetsAreRejected(): void
    {
        try {
            Version20261019_H22aAccountingEntry::plannedSql(new Schema());
            self::fail('Missing prerequisite tables must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required weg table is missing', $exception->getMessage());
        }

        $schema = Schema::editor();
        foreach (['weg', 'accounting_period', 'user', 'dienstleister', 'accounting_entry'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $this->expectException(\UnexpectedValueException::class);
        Version20261019_H22aAccountingEntry::plannedSql($schema->create());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261019_H22aAccountingEntry($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
