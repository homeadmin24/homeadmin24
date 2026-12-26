<?php

declare(strict_types=1);

namespace App\Tests\Quality;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20261020_H22bAccountingSourceLinks;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 2) . '/migrations/Version20261020_H22bAccountingSourceLinks.php';

final class AccountingSourceLinksMigrationTest extends TestCase
{
    public function testMigrationAddsOnlyLinkAndMappingTablesWithExplicitTenantForeignKeys(): void
    {
        $snapshot = $this->schema(['accounting_entry', 'rechnung', 'weg', 'user', 'legacy_weg_assignment', 'zahlung']);
        $sql = Version20261020_H22bAccountingSourceLinks::plannedSql($snapshot);

        self::assertCount(8, $sql);
        self::assertTrue($snapshot->hasTable('zahlung'));
        self::assertStringContainsString('UNIQ_ACCOUNTING_INVOICE_POSITION', $sql[0]);
        self::assertStringContainsString('UNIQ_LEGACY_SOURCE_TARGET', $sql[4]);
        self::assertStringContainsString('source_version', $sql[4]);
        self::assertStringNotContainsString('UPDATE ', implode(' ', $sql));
        self::assertStringNotContainsString('DROP ', implode(' ', $sql));
    }

    public function testMigrationRejectsMissingAssignmentOrExistingTarget(): void
    {
        try {
            Version20261020_H22bAccountingSourceLinks::plannedSql($this->schema(['accounting_entry', 'rechnung', 'weg', 'user']));
            self::fail('Missing explicit legacy assignment table must be rejected');
        } catch (\UnexpectedValueException $exception) {
            self::assertSame('Required legacy_weg_assignment table is missing', $exception->getMessage());
        }

        $this->expectException(\UnexpectedValueException::class);
        Version20261020_H22bAccountingSourceLinks::plannedSql($this->schema(['accounting_entry', 'rechnung', 'weg', 'user', 'legacy_weg_assignment', 'accounting_entry_invoice_link']));
    }

    public function testRollbackIsRefused(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Version20261020_H22bAccountingSourceLinks($connection, new \Psr\Log\NullLogger()))->down(new Schema());
    }

    /** @param list<string> $names */
    private function schema(array $names): Schema
    {
        $schema = Schema::editor();
        foreach ($names as $name) {
            $schema->addTable(Table::editor()->setUnquotedName($name)->addColumn(Column::editor()->setUnquotedName('id')->setTypeName('integer')->create())->create());
        }

        return $schema->create();
    }
}
