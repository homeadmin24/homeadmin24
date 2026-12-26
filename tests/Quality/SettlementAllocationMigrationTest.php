<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261024_H24bSettlementAllocation;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261024_H24bSettlementAllocation.php';

final class SettlementAllocationMigrationTest extends TestCase
{
    public function testMigrationAddsReviewedSignedAllocationsWithRestrictiveForeignKeys(): void
    {
        $schema = Schema::editor();
        foreach (['weg', 'user', 'accounting_entry', 'bank_transaction'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }

        $sql = Version20261024_H24bSettlementAllocation::plannedSql($schema->create());

        self::assertCount(7, $sql);
        self::assertStringContainsString('bank_amount_minor_units BIGINT NOT NULL', $sql[0]);
        self::assertStringContainsString('status VARCHAR(20) NOT NULL', $sql[0]);
        self::assertStringContainsString('supersedes_id INT DEFAULT NULL', $sql[0]);
        self::assertSame(6, \count(array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'FOREIGN KEY'))));
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMissingPrerequisiteAndExistingTableAreRejected(): void
    {
        try {
            Version20261024_H24bSettlementAllocation::plannedSql(new Schema());
            self::fail('Missing prerequisites must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required weg table is missing', $exception->getMessage());
        }
        $schema = Schema::editor();
        foreach (['weg', 'user', 'accounting_entry', 'bank_transaction', 'accounting_entry_payment_allocation'] as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }
        $this->expectException(\UnexpectedValueException::class);
        Version20261024_H24bSettlementAllocation::plannedSql($schema->create());
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261024_H24bSettlementAllocation($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }
}
