<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261025_H25bLegacyBackfillBatch;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261025_H25bLegacyBackfillBatch.php';

final class LegacyBackfillBatchMigrationTest extends TestCase
{
    public function testMigrationAddsOnlyBatchAndResumeProgressTables(): void
    {
        $schema = Schema::editor();
        foreach (['weg', 'accounting_period', 'user'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }

        $sql = Version20261025_H25bLegacyBackfillBatch::plannedSql($schema->create());

        self::assertCount(6, $sql);
        self::assertStringContainsString('UNIQ_BACKFILL_BATCH_PLAN', $sql[0]);
        self::assertStringContainsString('UNIQ_BACKFILL_ITEM_SOURCE', $sql[4]);
        self::assertStringContainsString('operation_sha256 VARCHAR(64) NOT NULL', $sql[4]);
        self::assertSame(4, \count(array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'FOREIGN KEY'))));
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisitesAndExistingTargetsAreRejected(): void
    {
        try {
            Version20261025_H25bLegacyBackfillBatch::plannedSql(new Schema());
            self::fail('Missing prerequisites must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required weg table is missing', $exception->getMessage());
        }
        $schema = Schema::editor();
        foreach (['weg', 'accounting_period', 'user', 'legacy_backfill_batch'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $this->expectException(\UnexpectedValueException::class);
        Version20261025_H25bLegacyBackfillBatch::plannedSql($schema->create());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261025_H25bLegacyBackfillBatch($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
