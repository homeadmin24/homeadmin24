<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261017_H21AccountingPeriod;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261017_H21AccountingPeriod.php';

final class AccountingPeriodMigrationTest extends TestCase
{
    public function testFreshSchemaMigrationAddsOnlyTheCanonicalPeriodTable(): void
    {
        $schema = $this->schemaWithTables(['weg' => ['id']]);

        $sql = Version20261017_H21AccountingPeriod::plannedSql($schema);

        self::assertSame([
            'CREATE TABLE accounting_period (id INT AUTO_INCREMENT NOT NULL, weg_id INT NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, status VARCHAR(20) NOT NULL, locked_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, revision INT NOT NULL, INDEX IDX_ACCOUNTING_PERIOD_WEG_STATUS_START (weg_id, status, start_date), UNIQUE INDEX UNIQ_ACCOUNTING_PERIOD_WEG_RANGE (weg_id, start_date, end_date), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
            'ALTER TABLE accounting_period ADD CONSTRAINT FK_ACCOUNTING_PERIOD_WEG FOREIGN KEY (weg_id) REFERENCES weg (id) ON DELETE CASCADE',
        ], $sql);
        self::assertFalse($schema->hasTable('accounting_period'), 'Planning must not mutate the supplied schema snapshot.');
    }

    public function testSyntheticLegacySchemaKeepsAllExistingTablesAndReceivesNoBackfill(): void
    {
        $schema = $this->schemaWithTables(['weg' => ['id'], 'zahlung' => ['id', 'jahr']]);

        $sql = Version20261017_H21AccountingPeriod::plannedSql($schema);

        self::assertTrue($schema->hasTable('zahlung'));
        self::assertTrue($schema->getTable('zahlung')->hasColumn('jahr'));
        self::assertStringNotContainsString('UPDATE ', implode(';', $sql));
        self::assertStringNotContainsString('DROP ', implode(';', $sql));
    }

    public function testMissingWegOrUnexpectedExistingTargetIsRejected(): void
    {
        try {
            Version20261017_H21AccountingPeriod::plannedSql(new Schema());
            self::fail('Expected missing WEG table to be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required WEG table is missing', $exception->getMessage());
        }

        $schema = $this->schemaWithTables(['weg' => ['id'], 'accounting_period' => ['id']]);

        $this->expectException(\UnexpectedValueException::class);
        Version20261017_H21AccountingPeriod::plannedSql($schema);
    }

    public function testMigrationRefusesDestructiveRollback(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261017_H21AccountingPeriod($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }

    /** @param array<string, list<string>> $tables */
    private function schemaWithTables(array $tables): Schema
    {
        $schema = Schema::editor();
        foreach ($tables as $tableName => $columnNames) {
            $table = Table::editor()->setUnquotedName($tableName);
            foreach ($columnNames as $columnName) {
                $table->addColumn(Column::editor()->setUnquotedName($columnName)->setTypeName('integer')->create());
            }
            $schema->addTable($table->create());
        }

        return $schema->create();
    }
}
